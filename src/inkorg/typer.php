<?php

declare(strict_types=1);

/**
 * Typer, avsikter, åtgärder och brådska för Inkorgens ärenden.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/*
 * Inkorg (MVP). Tar emot mejl via hook.php (inbox.ingest), klassar i två steg:
 * 1) regler från UI (data/.private/inkorg/rules.json), första träffen i ordning vinner;
 * 2) valfri billig modell (tenants/{id}/llm/inkorg-llm.json eller env XAI_API_KEY), annars «Oklassad».
 * Inget skickas härifrån. All data ligger i data/.private (403 från webben).
 */

const FLOW_INKORG_REVIEW_BELOW = 70;

/** Gränsen för «Behöver granskas». Inställningen review_min_confidence vinner, annars 70. */
function flow_inkorg_review_min_confidence(): int
{
    return (int) (flow_inkorg_settings()['review_min_confidence'] ?? FLOW_INKORG_REVIEW_BELOW);
}

function flow_inkorg_review_field_min(): float
{
    return flow_inkorg_review_min_confidence() / 100;
}

function flow_inkorg_type_intent(string $type): string
{
    return match (flow_inkorg_type_new($type)) {
        'Ny lead' => 'kop',
        'Support', 'Service' => 'support',
        'Information' => 'information',
        'Skräp' => 'skrap',
        default => '',
    };
}

/** Produktetiketter på ärendet, som text till promptens exempel. */
function flow_inkorg_thread_product_label(string $tid): string
{
    if ($tid === '') {
        return '';
    }
    $tags = array_map('strval', (array) (flow_inkorg_thread_meta($tid)['tags'] ?? []));
    $known = flow_inkorg_tags();
    $names = [];
    foreach (['sol', 'batteri', 'elbilsladdare'] as $id) {
        if (in_array($id, $tags, true)) {
            $names[] = (string) ($known[$id]['name'] ?? $id);
        }
    }

    return implode(', ', $names);
}

function flow_inkorg_types(): array
{
    return [
        'Kunder och leads' => ['Ny lead', 'Service', 'Bokning/ombokning'],
        'Order' => ['Order'],
        'Kräver åtgärd' => ['Kräver åtgärd från oss'],
        'Lågt värde' => ['Information', 'Skräp'],
        'Oklassad' => ['Oklassad'],
    ];
}

/** Typer som väljs i rullistan (Support finns inte där längre). */
function flow_inkorg_type_list(): array
{
    return array_merge(...array_values(flow_inkorg_types()));
}

/** Typer som får lagras: rullistan + Support, som automatisk klassning och gamla rader fortfarande har. */
function flow_inkorg_type_store_list(): array
{
    return array_values(array_unique(array_merge(flow_inkorg_type_list(), ['Support'])));
}

/** Gamla länkar och sparade rader med typ=Support visas som Service (samma lista). Rader ändras inte. */
function flow_inkorg_type_url(string $typ): string
{
    return $typ === 'Support' ? 'Service' : $typ;
}

/** Texten Grok svarar när ingen av de fasta klassningarna passar. */
const FLOW_INKORG_LLM_NO_FIT = 'Grok hittar ingen lämplig klassning';

/**
 * Grok-visningsnamn → lagringsnamn. Bara dessa åtta får Grok välja.
 * Information (bara lagras, ingen åtgärd) och Kräver åtgärd från oss är skilda klasser. Oklassad är inget tillåtet svar.
 *
 * @return array<string, string>
 */
function flow_inkorg_llm_type_display_map(): array
{
    return [
        'Lead' => 'Ny lead',
        'Service' => 'Service',
        'Support' => 'Support',
        'Ombokning' => 'Bokning/ombokning',
        'Order' => 'Order',
        'Information' => 'Information',
        'Kräver åtgärd från oss' => 'Kräver åtgärd från oss',
        'Skräp' => 'Skräp',
    ];
}

/**
 * Typer Grok får välja, med visningsnamn (så som de står i prompten).
 *
 * @return list<string>
 */
function flow_inkorg_llm_type_list(): array
{
    return array_keys(flow_inkorg_llm_type_display_map());
}

/** Grok-typ → lagringsnamn. Förstår visningsnamn och lagringsnamn. Tomt när svaret inte är en tillåten klassning. */
function flow_inkorg_llm_accept_type(string $type): string
{
    $raw = trim($type);
    if ($raw === '') {
        return '';
    }
    $map = flow_inkorg_llm_type_display_map();
    $lower = mb_strtolower($raw);
    // Äldre visningsnamn i gamla svar och exempel.
    if ($lower === mb_strtolower('Information (kräver åtgärd från oss)')) {
        return 'Kräver åtgärd från oss';
    }
    foreach ($map as $display => $stored) {
        if ($lower === mb_strtolower($display)) {
            return $stored;
        }
    }
    foreach ($map as $stored) {
        if ($lower === mb_strtolower($stored)) {
            return $stored;
        }
    }

    return '';
}

/** Produktord xAI får sätta. Support är inte en produkt. Kundens lista (krok templates, nyckel inkorg_llm_products), utan krok tom. */
function flow_inkorg_llm_products(): array
{
    $own = flow_ext_template('inkorg_llm_products');

    return is_array($own) ? array_values($own) : [];
}

/** Senaste mejlet som har en känd typ. Tom typ på ett senare svar räknas inte. */
function flow_inkorg_pick_type(array $messages): string
{
    for ($i = count($messages) - 1; $i >= 0; $i--) {
        $msg = $messages[$i];
        if (!is_array($msg)) {
            continue;
        }
        $type = flow_inkorg_type_new(trim((string) (($msg['labels']['type'] ?? ''))));
        if (in_array($type, flow_inkorg_type_store_list(), true)) {
            return $type;
        }
    }

    return '';
}

/** @param array<string, mixed> $labels @param list<array<string, mixed>> $messages */
function flow_inkorg_labels_with_type(array $labels, array $messages): array
{
    $type = flow_inkorg_pick_type($messages);
    if ($type !== '') {
        $labels['type'] = $type;
    }

    return $labels;
}

/** Gamla typer (före 2026-10-15) → nya (Sam): befintlig kund/fråga/ärende/klagomål = Support, signering = Information, Spara bort, lågt värde = Skräp. */
function flow_inkorg_type_map(): array
{
    return ['Fråga från befintlig kund' => 'Support', 'Ärende från befintlig kund' => 'Support', 'Klagomål' => 'Support',
        'Reklamation' => 'Service', 'Fel' => 'Service',
        'Signering/dokument' => 'Information', 'Spara' => 'Information', 'Nyhetsbrev/reklam' => 'Skräp',
        'Säljförsök till oss' => 'Skräp', 'Skräp/nätfiske' => 'Skräp'];
}

function flow_inkorg_type_new(string $type): string
{
    return flow_inkorg_type_map()[$type] ?? $type;
}

/** Åtgärd och prioritet visas inte längre; de härleds ur typen för intern sortering. */
function flow_inkorg_derived_action(string $type): string
{
    return match ($type) {
        'Information', 'Order' => 'arkivera',
        'Skräp' => 'radera',
        'Kräver åtgärd från oss' => 'åtgärda',
        default => 'svara',
    };
}

function flow_inkorg_default_priority(string $type): int
{
    if ($type === 'Ny lead') {
        return 1;
    }
    if (in_array($type, ['Service', 'Support', 'Bokning/ombokning', 'Kräver åtgärd från oss'], true)) {
        return 2;
    }
    if ($type === 'Information' || $type === 'Order') {
        return 4;
    }
    if ($type === 'Oklassad') {
        return 3;
    }
    return 4;
}

function flow_inkorg_is_customer_type(string $type): bool
{
    return in_array($type, flow_inkorg_types()['Kunder och leads'], true) || $type === 'Kräver åtgärd från oss';
}

/** Höj prioritet om texten träffar listan «hoj-prio» (redigeras på Regler-sidan). */
function flow_inkorg_urgent(string $text): bool
{
    foreach (flow_inkorg_list_entries('hoj-prio') as $e) {
        if (flow_inkorg_entry_hits($text, $e) > 0) {
            return true;
        }
    }
    return false;
}
