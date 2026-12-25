<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/../flow_ext.php';

/**
 * Namngivna delar som kunden kan ge till den gemensamma Ordrar-kärnan (src/adminflode/ordrar.php).
 * Kunden registrerar dem under krokens nyckel 'adminflode' i sin hooks.php. Saknas krok eller namn används kärnans standard.
 *
 * @return array<string, string> [namn => svensk dokumentation]
 */
function af_ordrar_part_names(): array
{
    return [
        'page_slug' => 'Sid-slug (p=) som Ordrar-länkarna använder. Standard: flode.',
        'fortnox_skip_unconnected' => 'Sant/falskt: hoppa över Fortnox-skrivningen. null (standard) ger kärnans regel: demoläge, externa anrop av eller Fortnox ej kopplat.',
        'texts' => '[nyckel => sträng]: kundens egna texter i Ordrar-vyn; saknad nyckel ger kärnans standard, se af_ordrar_text_defaults().',
        'install_lead' => '[namn => Closure]: kundens ledtidsregel för installationsdag. Namn: applies(): bool, has_battery(array $row): bool, earliest(array $row): DateTimeImmutable, apply_floor(DateTimeImmutable $day, bool $battery, ?DateTimeImmutable $today): DateTimeImmutable, assert(array $row, string $chosen): void, help(array $row): string, date_min_attr(array $row, string $currentYmd): string, book_help_note(): string. Saknas delen eller namnet gäller standard: ingen ledtidsregel.',
        'deleted_storage' => '[namn => Closure]: kundens JSON-lagring för raderingslistan (Ordrar-raderingar). Namn: json_read(): array läser kundens lista i formen [\'ids\' => ..., \'hs\' => ...]; json_write(array $doc): void skriver den och kastar RuntimeException(\'Kunde inte spara raderingen.\') vid fel. JSON-lagring används bara när båda namnen finns. Saknas delen gäller kärnans standard: ingen JSON-lagring, bara SQL.',
        'address_relookup' => '[namn => Closure]: kundens Lantmäteriet-uppslag vid adressändring, vid Bekräfta, vid Objekt-sparning och när ordern skapas. Namn: after_change(array $before, array $row, ?array $reminder): array; reset_state(array $row): array; after_objekt_save(array $row): array; error_text(array $open): string; refresh_button(int $orderId): string; remember_choices(array $suggest): void; on_create(FlowStore $store, array $row): array; bekrafta_prepare(array $row, ?array $reminder): ?array (null ger kärnans väg). Saknas delen eller namnet gäller kärnans standard: inget uppslag, raden oförändrad, texten tom.',
        'identity_required' => '[namn => Closure]: kundens identitetskrav i det administrativa flödet. Namn: bekrafta_missing(array $row): array (lista strängar som saknas för «Skapa order och boka» före priset); gate(array $row): bool (sant = ordern stannar i Bekräfta tills identiteten är komplett). Saknas delen eller namnet gäller kärnans standard: inga identitetskrav, gate av.',
        'fortnox_identity' => '[namn => Closure]: kundens blockerande identitetskrav för Fortnox-steget. Namn: blocking_gaps(array $row): array (lista strängar, t.ex. \'personnummer\', som stoppar Fortnox-steget och läggs FÖRE produkt/pris i af_ordrar_fortnox_missing; Closure ansvarar själv för eventuell Lantmäteriet-komplettering). Finns blocking_gaps blockerar kunden: kärnans hoppa-över-regel (af_ordrar_fortnox_identity_gap) är då avstängd. Saknas delen eller namnet gäller kärnans standard: identitet krävs inte, saknad identitet hoppar över Fortnox-skrivningen.',
        'order_schema' => 'Sant/falskt eller Closure som ger sant/falskt: får kärnans Ordrar-repository köra schema (DDL och flaggor) för kunden. Bara bool true räknas. Standard false: kärnan kör inget schema, ingen DDL och inga flaggor. Sätts bara av en kund som äger schemat (Flow).',
        'orders_live' => 'Sant/falskt eller Closure som ger sant/falskt: får kärnans orders/integrations köra Fortnox live när FLOW_ORDERS_INTEGRATIONS=live. Bara bool true räknas. Standard false: kärnan kör aldrig Fortnox live (tidigare hardkodat `false &&`). Sätts av en kund som äger live-kopplingen (Flow).',
        'order_panels' => '[namn => värde]: kundens val i ordersidans panel-svar (af_order_panels). Namn: include_lm: bool (bara true räknas): svaret får nyckeln \'lm\' (uppslagsrutan) först; html_filter: Closure(string $html): string som körs på varje kort, head och menu innan svaret returneras. Saknas delen eller namnet gäller kärnans standard: ingen \'lm\'-nyckel, och html_filter = af_hide_etapp1_html.',
        'delivery_choice' => '[namn => Closure]: kundens val av önskad leverans i Beställ. Namn: html(array $proposal): ?string ger leveransrutan (null ger kärnans låsta datum; rutan äger fältet onskad_leverans), apply(array $row, array $input, string $computed): array läser valet vid Spara/Beställ och sätter raden leverans_val (tomt = beräknat från installationen, datum = eget datum i onskad_leverans, snarast). Standard: låst datum.',
        'payout_swish' => '[namn => Closure]: kundens Swish-utbetalning för Inbyte i stället för kreditfaktura i Fortnox. Namn: enabled(): bool; send(array $row, array $payout): array{ok:bool,code:string,message:string} skickar utbetalningen och kastar aldrig; refresh(array $row): array{ok:bool,message:string} hämtar status; locked(array $row, array $payout): bool låser raden när en aktiv utbetalning finns; status_html(array $row, array $payout): string ger raden Swish-status:; buttons(array $row, array $payout): list<array{field:string,label:string}> ger knapparna Hämta status/Försök igen med Swish; flash(array $row, array $payout, string $fallback): string. Saknas delen (standard) betalas Inbyte inte ut med Swish: kreditfaktura som förut och ingen Swish-status. Goodwill berörs aldrig.',
        'ordrar_functions' => '[namn => funktionsnamn (sträng) eller null]: kundens egna funktioner för de systerfunktioner som kärnfilerna anropar (restore-, state-, raderings-, delete-undo-, payout-, Fortnox-, purchase-, orders- och order_panels-filerna). Giltiga namn: se af_ordrar_sibling_names(). Sträng = kundens funktion. null = kunden har ingen sådan funktion: svaret är null och kärnans funktion används inte som reserv. Saknas delen eller namnet (eller är värdet tomt eller inte en befintlig funktion) används kärnans funktion ur af_ordrar_sibling_map() om den finns, annars ingen.',
    ];
}

/**
 * Kärnans standardtexter i Ordrar-vyn. Kunden kan ersätta dem med delen 'texts' (se af_ordrar_text()).
 *
 * @return array<string, string> [nyckel => svensk text]
 */
function af_ordrar_text_defaults(): array
{
    return [
        'esign_signed' => 'E-signeringen är signerad.',
        'esign_viewed' => 'Kunden har öppnat e-signeringen. Vi väntar på signering innan föranmälan kan gå vidare.',
        'esign_started' => 'E-signeringen är startad hos AgentApi. Vi väntar på signering innan föranmälan kan gå vidare.',
        'esign_sent' => 'E-signeringen är skickad till kunden',
        'esign_ellevio_idle' => 'E-signeringen till Ellevio startas hos AgentApi när du trycker Nästa.',
        'esign_ellevio_unsent' => 'E-signeringen till Ellevio är inte skickad till kunden.',
        'esign_card_kicker' => 'E-signering',
        'esign_module_missing' => 'E-signeringsmodulen saknas.',
    ];
}

/**
 * Hämtar en Ordrar-text: kundens sträng ur delen 'texts' när den finns och inte är tom, annars kärnans standard.
 * Okänd nyckel är ett programmeringsfel och kastar undantag.
 */
function af_ordrar_text(string $key): string
{
    $defaults = af_ordrar_text_defaults();
    if (!array_key_exists($key, $defaults)) {
        throw new InvalidArgumentException('Okänd Ordrar-text: ' . $key);
    }
    $own = af_ordrar_part('texts', []);
    if (is_array($own) && isset($own[$key]) && is_string($own[$key]) && trim($own[$key]) !== '') {
        return $own[$key];
    }

    return $defaults[$key];
}

/**
 * Kundens ledtidsregel-namn ur delen 'install_lead', bara när värdet är en Closure. Annars null (kärnans standard gäller).
 */
function af_ordrar_lead_closure(string $name): ?\Closure
{
    $lead = af_ordrar_part('install_lead', []);
    if (!is_array($lead) || !isset($lead[$name]) || !$lead[$name] instanceof \Closure) {
        return null;
    }

    return $lead[$name];
}

/** Gäller kundens ledtidsregel för den här tenanten? Standard: nej. */
function af_ordrar_lead_applies(): bool
{
    $fn = af_ordrar_lead_closure('applies');
    $value = $fn === null ? false : $fn();

    return is_bool($value) ? $value : false;
}

/** Innehåller ordern batteri (för ledtidsregeln)? Standard: nej. */
function af_ordrar_lead_has_battery(array $row): bool
{
    $fn = af_ordrar_lead_closure('has_battery');
    $value = $fn === null ? false : $fn($row);

    return is_bool($value) ? $value : false;
}

/** Tidigaste installationsdag för ordern. Standard: kärnans produktregel utan golv. */
function af_ordrar_lead_earliest(array $row): DateTimeImmutable
{
    $fn = af_ordrar_lead_closure('earliest');
    $value = $fn === null ? null : $fn($row);
    if ($value instanceof DateTimeImmutable) {
        return $value;
    }

    return af_ordrar_book_earliest_day((string) (af_purchase_normalize_kind($row['kind'] ?? '') ?? ''));
}

/** Lyfter dagen till kundens golv när regeln gäller. Standard: dagen oförändrad. */
function af_ordrar_lead_apply_floor(DateTimeImmutable $day, bool $battery, ?DateTimeImmutable $today = null): DateTimeImmutable
{
    $fn = af_ordrar_lead_closure('apply_floor');
    $value = $fn === null ? null : $fn($day, $battery, $today);

    return $value instanceof DateTimeImmutable ? $value : $day;
}

/** Kastar när vald dag är före kundens första tillåtna dag. Standard: ingenting. */
function af_ordrar_lead_assert(array $row, string $chosen): void
{
    $fn = af_ordrar_lead_closure('assert');
    if ($fn !== null) {
        $fn($row, $chosen);
    }
}

/** Hjälptext under datumväljaren. Standard: tom. */
function af_ordrar_lead_help(array $row): string
{
    $fn = af_ordrar_lead_closure('help');
    $value = $fn === null ? '' : $fn($row);

    return is_string($value) ? $value : '';
}

/** min-attributet för datumväljaren. Standard: tomt. */
function af_ordrar_lead_date_min_attr(array $row, string $currentYmd): string
{
    $fn = af_ordrar_lead_closure('date_min_attr');
    $value = $fn === null ? '' : $fn($row, $currentYmd);

    return is_string($value) ? $value : '';
}

/** Extra text i hjälptexten för batteri i Boka (efter «dock tidigast …»). Standard: tom. */
function af_ordrar_lead_book_help_note(): string
{
    $fn = af_ordrar_lead_closure('book_help_note');
    $value = $fn === null ? '' : $fn();

    return is_string($value) ? $value : '';
}

/**
 * Kundens JSON-del för raderingslistan ('deleted_storage'), bara när värdet är en Closure. Annars null (kärnans standard gäller).
 * $name är json_read eller json_write.
 */
function af_ordrar_deleted_json_closure(string $name): ?\Closure
{
    $storage = af_ordrar_part('deleted_storage', []);
    if (!is_array($storage) || !isset($storage[$name]) || !$storage[$name] instanceof \Closure) {
        return null;
    }

    return $storage[$name];
}

/** Är kundens JSON-lagring för raderingslistan aktiv? Sant bara när både json_read och json_write är Closures. Standard: nej. */
function af_ordrar_deleted_json_enabled(): bool
{
    return af_ordrar_deleted_json_closure('json_read') !== null && af_ordrar_deleted_json_closure('json_write') !== null;
}

/** Läser kundens JSON-lista för raderingar. Utan kundens del: tom lista. */
function af_ordrar_deleted_json_read(): array
{
    $fn = af_ordrar_deleted_json_closure('json_read');
    if ($fn === null) {
        return [];
    }
    $value = $fn();

    return is_array($value) ? $value : [];
}

/** Skriver kundens JSON-lista för raderingar. Utan kundens del kastas undantag (ingen tyst förlust). */
function af_ordrar_deleted_json_write(array $doc): void
{
    $fn = af_ordrar_deleted_json_closure('json_write');
    if ($fn === null) {
        throw new RuntimeException('Kunde inte spara raderingen.');
    }
    $fn($doc);
}

/**
 * Kundens del address_relookup ur krokens 'adminflode', bara när värdet är en Closure. Annars null (kärnans standard gäller).
 */
function af_ordrar_addr_closure(string $name): ?\Closure
{
    $relookup = af_ordrar_part('address_relookup', []);
    if (!is_array($relookup) || !isset($relookup[$name]) || !$relookup[$name] instanceof \Closure) {
        return null;
    }

    return $relookup[$name];
}

/** Nytt Lantmäteriet-uppslag efter adressändring. Standard: raden oförändrad, inget uppslag. */
function af_ordrar_addr_after_change(array $before, array $row, ?array $reminder): array
{
    $fn = af_ordrar_addr_closure('after_change');
    $value = $fn === null ? null : $fn($before, $row, $reminder);

    return is_array($value) ? $value : $row;
}

/** Nollställer uppslagsstatus när Bekräfta sparas. Standard: raden oförändrad. */
function af_ordrar_addr_reset_state(array $row): array
{
    $fn = af_ordrar_addr_closure('reset_state');
    $value = $fn === null ? null : $fn($row);

    return is_array($value) ? $value : $row;
}

/** Sätter uppslagsfel efter Objekt-sparning. Standard: raden oförändrad. */
function af_ordrar_addr_after_objekt_save(array $row): array
{
    $fn = af_ordrar_addr_closure('after_objekt_save');
    $value = $fn === null ? null : $fn($row);

    return is_array($value) ? $value : $row;
}

/** Uppslagsfelet som visas i Status-kortet. Standard: tom text. */
function af_ordrar_addr_error_text(array $open): string
{
    $fn = af_ordrar_addr_closure('error_text');
    $value = $fn === null ? null : $fn($open);

    return is_string($value) ? $value : '';
}

/** HTML för knappen «uppdatera fastighet». Standard: tom sträng (ingen knapp). */
function af_ordrar_addr_refresh_button(int $orderId): string
{
    $fn = af_ordrar_addr_closure('refresh_button');
    $value = $fn === null ? null : $fn($orderId);

    return is_string($value) ? $value : '';
}

/** Sparar uppslagets kandidater för on_create. Standard: ingenting. */
function af_ordrar_addr_remember_choices(array $suggest): void
{
    $fn = af_ordrar_addr_closure('remember_choices');
    if ($fn !== null) {
        $fn($suggest);
    }
}

/** Uppslag när ordern skapas. Standard: raden oförändrad. */
function af_ordrar_addr_on_create(FlowStore $store, array $row): array
{
    $fn = af_ordrar_addr_closure('on_create');
    $value = $fn === null ? null : $fn($store, $row);

    return is_array($value) ? $value : $row;
}

/**
 * Ersätter hela uppslaget i Bekräfta. Returnerar ['row' => ..., 'suggest' => ...] eller null för kärnans väg (standard).
 *
 * @return array{row:array<string,mixed>,suggest:array<string,mixed>}|null
 */
function af_ordrar_addr_bekrafta_prepare(array $row, ?array $reminder): ?array
{
    $fn = af_ordrar_addr_closure('bekrafta_prepare');
    $value = $fn === null ? null : $fn($row, $reminder);
    if (!is_array($value) || !is_array($value['row'] ?? null) || !is_array($value['suggest'] ?? null)) {
        return null;
    }

    return $value;
}

/**
 * Kundens del payout_swish: anropar Closure $name med $args. Null när kunden saknar delen eller namnet (andra kunder).
 */
function af_ordrar_swish_part(string $name, mixed ...$args): mixed
{
    $part = af_ordrar_part('payout_swish', []);
    if (!is_array($part) || !isset($part[$name]) || !$part[$name] instanceof \Closure) {
        return null;
    }

    return $part[$name](...$args);
}

/**
 * Kundens del identity_required ur krokens 'adminflode', bara när värdet är en Closure. Annars null (kärnans standard gäller).
 */
function af_ordrar_identity_closure(string $name): ?\Closure
{
    $identity = af_ordrar_part('identity_required', []);
    if (!is_array($identity) || !isset($identity[$name]) || !$identity[$name] instanceof \Closure) {
        return null;
    }

    return $identity[$name];
}

/** Saknade identitetsuppgifter för «Skapa order och boka» (före priset). Standard: inga. */
function af_ordrar_identity_bekrafta_missing(array $row): array
{
    $fn = af_ordrar_identity_closure('bekrafta_missing');
    $value = $fn === null ? [] : $fn($row);
    if (!is_array($value)) {
        return [];
    }

    return array_values(array_filter($value, static fn (mixed $item): bool => is_string($item)));
}

/** Ska ordern stanna i Bekräfta tills identiteten är komplett? Standard: nej. */
function af_ordrar_identity_gate(array $row): bool
{
    $fn = af_ordrar_identity_closure('gate');
    $value = $fn === null ? false : $fn($row);

    return is_bool($value) ? $value : false;
}

/**
 * Får kärnan köra schema (DDL och flaggor) för den här tenanten? Bara bool true räknas som sant; strängar, 1 och andra
 * värden är false, och en Closure som ger icke-bool är false. Standard: nej.
 */
function af_ordrar_order_schema(): bool
{
    return af_ordrar_part('order_schema', false) === true;
}

/**
 * Får kärnans orders/integrations köra Fortnox live för den här tenanten? Bara bool true räknas som sant; strängar, 1 och
 * andra värden är false, och en Closure som ger icke-bool är false. Standard: nej (kärnan kör aldrig Fortnox live).
 */
function af_ordrar_orders_live(): bool
{
    return af_ordrar_part('orders_live', false) === true;
}

/**
 * Hämtar en del från kundens krok 'adminflode'. Är delen en Closure anropas den med $args, annars returneras värdet
 * som det är (strängar, även om de liknar ett funktionsnamn, är alltid värden).
 * Saknas kundkrok, array eller nyckel returneras $default. Okänt namn är ett programmeringsfel och kastar undantag.
 */
function af_ordrar_part(string $name, mixed $default = null, mixed ...$args): mixed
{
    if (!array_key_exists($name, af_ordrar_part_names())) {
        throw new InvalidArgumentException('Okänd Ordrar-del: ' . $name);
    }
    // flow_ext returnerar null när kunden saknar kundkod eller kroken, då gäller standarden.
    $parts = flow_ext('adminflode');
    if (!is_array($parts) || !array_key_exists($name, $parts)) {
        return $default;
    }
    $value = $parts[$name];

    return $value instanceof \Closure ? $value(...$args) : $value;
}

/**
 * Karta över systerfunktionerna som kärnfilerna (restore-, state-, raderings-, payout- och Fortnox-filerna samt
 * purchase och orders) anropar villkorligt eller direkt. Nyckeln är funktionsnamnet utan inledande 'af_' och det namn
 * kunden använder i delen 'ordrar_functions'; värdet är kärnans funktionsnamn (med af_). Kunden pekar ut sina egna
 * versioner med delen 'ordrar_functions' (se af_ordrar_sibling()); en kund kan också registrera null för ett namn
 * som den saknar. src/adminflode/ordrar.php anropar purchase-funktionerna (purchase_all, purchase_by_booking,
 * purchase_delete, purchase_product_choice_error/_text, purchase_product_labels, purchase_reminder_name,
 * purchase_start, purchase_list, purchases_sql_pdo) och grinden ordrar_fortnox_identity_gap (steg 6d-1+2a) bara via
 * sibling. src/adminflode/ordrar.php anropar också sju ordrar_v3-funktioner (steg 6d-2b: ordrar_lista_bar_html,
 * ordrar_lista_cells, ordrar_lista_cells_fp, ordrar_lista_sort_key, ordrar_v3_fakturering_from_kalkyl, ordrar_v3_kind,
 * ordrar_v3_row_stamp_hash) bara via sibling. ordrar_is_slutfas och ordrar_lista_sort är de två övriga nycklarna (totalt
 * nio i steg 6d-2b) och finns i kartan men har inga anropsställen i ordrar.php idag (bara kommentarer). Steg 6d-3:
 * usort i ordrar.php anropar ordrar_lista_sort_cmp (funktionen ligger i ordrar_v3.php); strängen är reserven när nyckeln saknas.
 * src/adminflode/ordrar_fortnox.php anropar bara sina systerfunktioner via af_ordrar_sibling() och af_ordrar_sibling_call(). src/adminflode/order_panels.php gör det
 * för de sju panelfunktionerna (ordrar_visible_get, ordrar_v3_html, ordrar_v3_supports, ordrar_external_live,
 * ordrar_reminder_for_row, ordrar_prepare_open_identity, ordrar_resolve_store). src/adminflode/ordrar_delete_undo.php
 * anropar sina externa funktioner (purchase_sql_live, purchase_get, purchase_put, order_repository, ordrar_resolve_store,
 * ordrar_deleted_actor, ordrar_deleted_release) bara via sibling (steg 6b).
 *
 * @return array<string, string> [namn => kärnans funktionsnamn]
 */
function af_ordrar_sibling_map(): array
{
    return [
        'install_start' => 'af_ordrar_install_start',
        'vunnen_products' => 'af_ordrar_vunnen_products',
        'deleted_doc' => 'af_ordrar_deleted_doc',
        'deleted_blocks' => 'af_ordrar_deleted_blocks',
        'delete_audit' => 'af_ordrar_delete_audit',
        'delete_audit_list' => 'af_ordrar_delete_audit_list',
        'deleted_normalize' => 'af_ordrar_deleted_normalize',
        'order_kr' => 'af_ordrar_kr',
        'order_name' => 'af_ordrar_name',
        'order_url' => 'af_ordrar_url',
        'order_require' => 'af_ordrar_require',
        'order_invoice_number' => 'af_ordrar_invoice_number',
        'fortnox_account' => 'af_ordrar_fortnox_account',
        'fortnox_api_for' => 'af_ordrar_fortnox_api_for',
        'fortnox_price' => 'af_ordrar_fortnox_price',
        'purchase_put' => 'af_purchase_put',
        'purchase_patch' => 'af_purchase_patch',
        'order_repository' => 'af_order_repository',
        'ordrar_activity_append' => 'af_ordrar_activity_append',
        'ordrar_applicant_people' => 'af_ordrar_applicant_people',
        'ordrar_backfill_lookup' => 'af_ordrar_backfill_lookup',
        'ordrar_backfill_wants_dry' => 'af_ordrar_backfill_wants_dry',
        'ordrar_bekrafta_slutfor' => 'af_ordrar_bekrafta_slutfor',
        'ordrar_canonical_personnummer' => 'af_ordrar_canonical_personnummer',
        'ordrar_format_pnr' => 'af_ordrar_format_pnr',
        'ordrar_has_invoice' => 'af_ordrar_has_invoice',
        'ordrar_identity_missing' => 'af_ordrar_identity_missing',
        'ordrar_other_owners' => 'af_ordrar_other_owners',
        'ordrar_payouts' => 'af_ordrar_payouts',
        'ordrar_payouts_credit_locked' => 'af_ordrar_payouts_credit_locked',
        'ordrar_payouts_merge' => 'af_ordrar_payouts_merge',
        'ordrar_payouts_posted' => 'af_ordrar_payouts_posted',
        'ordrar_payouts_preserve_credits' => 'af_ordrar_payouts_preserve_credits',
        'ordrar_people_list' => 'af_ordrar_people_list',
        'ordrar_person_matches' => 'af_ordrar_person_matches',
        'ordrar_remember_leveransdatum' => 'af_ordrar_remember_leveransdatum',
        'ordrar_reminder_effect_lock' => 'af_ordrar_reminder_effect_lock',
        'ordrar_row_is_region_placeholder' => 'af_ordrar_row_is_region_placeholder',
        'ordrar_same_person' => 'af_ordrar_same_person',
        'ordrar_scrub_pnr' => 'af_ordrar_scrub_pnr',
        'ordrar_stamp_today' => 'af_ordrar_stamp_today',
        'ordrar_sync_lm_people' => 'af_ordrar_sync_lm_people',
        'ordrar_sync_matched_owner' => 'af_ordrar_sync_matched_owner',
        'ordrar_ui_kind' => 'af_ordrar_ui_kind',
        'purchase_amount' => 'af_purchase_amount',
        'purchase_cache_forget' => 'af_purchase_cache_forget',
        'purchase_get' => 'af_purchase_get',
        'purchase_normalize_kind' => 'af_purchase_normalize_kind',
        'purchase_sql_pdo' => 'af_purchase_sql_pdo',
        'ordrar_external_live' => 'af_ordrar_external_live',
        'ordrar_prepare_open_identity' => 'af_ordrar_prepare_open_identity',
        'ordrar_reminder_for_row' => 'af_ordrar_reminder_for_row',
        'ordrar_resolve_store' => 'af_ordrar_resolve_store',
        'ordrar_v3_html' => 'af_ordrar_v3_html',
        'ordrar_v3_supports' => 'af_ordrar_v3_supports',
        'ordrar_visible_get' => 'af_ordrar_visible_get',
        // Steg 6b (ordrar_delete_undo.php): de tre externa namnen som raderings-/ångra-filen anropar.
        'purchase_sql_live' => 'af_purchase_sql_live',
        'ordrar_deleted_actor' => 'af_ordrar_deleted_actor',
        'ordrar_deleted_release' => 'af_ordrar_deleted_release',
        // Steg 6d-1+2a (ordrar.php): tio purchase-funktioner och identity_gap-grinden. Flow har ingen
        // flow_ordrar_fortnox_identity_gap; den nyckeln är registrerad som null i Flows hooks.php.
        'purchase_all' => 'af_purchase_all',
        'purchase_by_booking' => 'af_purchase_by_booking',
        'purchase_delete' => 'af_purchase_delete',
        'purchase_product_choice_error' => 'af_purchase_product_choice_error',
        'purchase_product_choice_text' => 'af_purchase_product_choice_text',
        'purchase_product_labels' => 'af_purchase_product_labels',
        'purchase_reminder_name' => 'af_purchase_reminder_name',
        'purchase_start' => 'af_purchase_start',
        'purchase_list' => 'af_purchase_list',
        'purchases_sql_pdo' => 'af_purchases_sql_pdo',
        'ordrar_fortnox_identity_gap' => 'af_ordrar_fortnox_identity_gap',
        // Steg 6d-2b (ordrar.php): nio ordrar_v3-funktioner (src/adminflode/ordrar_v3.php och kunder/flow/ordrar_v3.php).
        // Nycklarna följer kartans regel (funktionsnamnet utan af_), inte v3_*-förkortningar.
        'ordrar_is_slutfas' => 'af_ordrar_is_slutfas',
        'ordrar_lista_bar_html' => 'af_ordrar_lista_bar_html',
        'ordrar_lista_cells' => 'af_ordrar_lista_cells',
        'ordrar_lista_cells_fp' => 'af_ordrar_lista_cells_fp',
        'ordrar_lista_sort' => 'af_ordrar_lista_sort',
        'ordrar_lista_sort_key' => 'af_ordrar_lista_sort_key',
        'ordrar_v3_fakturering_from_kalkyl' => 'af_ordrar_v3_fakturering_from_kalkyl',
        'ordrar_v3_kind' => 'af_ordrar_v3_kind',
        'ordrar_v3_row_stamp_hash' => 'af_ordrar_v3_row_stamp_hash',
        // Steg 6d-3 (ordrar.php): listsorteringens jämförelsefunktion (usort-anropet i ordrar.php; ordrar_v3.php).
        'ordrar_lista_sort_cmp' => 'af_ordrar_lista_sort_cmp',
        // Steg 6e (ordrar_delete_undo.php): cachernas rensning efter ångra-radering.
        'purchase_booking_ids_cache_path' => 'af_purchase_booking_ids_cache_path',
        'ordrar_v3_steps_forget' => 'af_ordrar_v3_steps_forget',
    ];
}

/**
 * Namnen på systerfunktionerna (nycklarna i af_ordrar_sibling_map()).
 *
 * @return list<string>
 */
function af_ordrar_sibling_names(): array
{
    return array_keys(af_ordrar_sibling_map());
}

/**
 * Funktionsnamnet som ska anropas för en systerfunktion, eller null när ingen finns.
 * Ordning: 1) explicit null i 'ordrar_functions' för namnet: svaret är null (ingen reserv till kärnan). 2) kundens sträng
 * när den är en befintlig funktion. 3) annars kärnans funktion ur kartan (af_ordrar_sibling_map()) om den finns; annars null.
 * Tomma strängar och icke-funktioner hoppas över som förut (reserv till kärnan).
 * Okänt namn är ett programmeringsfel och kastar undantag.
 *
 * Skillnad mot ett rent function_exists('flow_…'): finns kundens funktion inte men kärnans funktion gör det
 * används kärnans. Kundens version vinner alltid när den finns.
 * Från steg 6d-4 laddar kunder/flow/ordrar.php alltid kärnan (src/adminflode/ordrar.php) via sin fasad. Kärnan laddades redan
 * tidigare i vissa Flow-vägar, till exempel src/reminders/domain.php → AdminFlodePage.php. Eftersom Flows namn i delen
 * 'ordrar_functions' vinner når Flows fasader sina egna flow_-funktioner. Utanför tenant 1 används kärnans funktion, eller null
 * när den saknas (af_ordrar_sibling_call() kastar då RuntimeException för anrop som inte är grindade).
 * Explicit null är kundens bevis att funktionen inte finns hos kunden; då anropas aldrig kärnans funktion som reserv
 * (Flow registrerar så för ordrar_fortnox_identity_gap, så att heal-grinden i ordrar.php hoppas över som förut).
 */
function af_ordrar_sibling(string $name): ?string
{
    $map = af_ordrar_sibling_map();
    if (!array_key_exists($name, $map)) {
        throw new InvalidArgumentException('Okänd systerfunktion: ' . $name);
    }
    $own = af_ordrar_part('ordrar_functions', []);
    if (is_array($own) && array_key_exists($name, $own) && $own[$name] === null) {
        return null;
    }
    if (is_array($own) && isset($own[$name]) && is_string($own[$name]) && trim($own[$name]) !== '' && function_exists($own[$name])) {
        return $own[$name];
    }
    $core = $map[$name];

    return function_exists($core) ? $core : null;
}

/**
 * Anropar systerfunktionen $name (se af_ordrar_sibling()) med $args och returnerar dess värde.
 * Finns ingen funktion kastas RuntimeException: anropet görs bara där kärnan redan kräver funktionen.
 */
function af_ordrar_sibling_call(string $name, mixed ...$args): mixed
{
    $fn = af_ordrar_sibling($name);
    if ($fn === null) {
        throw new RuntimeException('Saknad systerfunktion: ' . $name);
    }

    return $fn(...$args);
}
