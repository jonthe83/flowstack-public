<?php

declare(strict_types=1);

/**
 * Listans katalog, sidstorlek, räknaretiketter och bas för sidan.
 *
 * Flyttat oförändrat ur src/inkorg_fast.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg_fast.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_fast_page_size(array $view, string $q): int
{
    if ($q === '') {
        if (function_exists('flow_inkorg_view_is_historik') && flow_inkorg_view_is_historik($view)) {
            return 20;
        }
    }

    return 50;
}

/** Laddar-indikator när cachen saknar nyckeln. Aldrig streck eller 0 som platshållare. */
const FLOW_INKORG_COUNT_PENDING = '…';

function flow_inkorg_count_label(array $counts, string $id): string
{
    if ($id === '' || !array_key_exists($id, $counts)) {
        return FLOW_INKORG_COUNT_PENDING;
    }
    $n = $counts[$id];
    if ($n === null || $n === '' || !is_numeric($n)) {
        return FLOW_INKORG_COUNT_PENDING;
    }
    if ((int) $n < 0) {
        return FLOW_INKORG_COUNT_PENDING;
    }

    return (string) (int) $n;
}

/** Regler och Vyer. De får inte bygga trådar eller läsa importindexet. */
function flow_inkorg_settings_request(): bool
{
    $page = strtolower(trim((string) ($_GET['p'] ?? '')));

    return $page === 'inkorg-regler' || $page === 'inkorg-vyer';
}

/** @param array<string, mixed> $bag */
function flow_inkorg_counts_all_zero(array $bag): bool
{
    $counts = $bag['counts'] ?? null;
    if (!is_array($counts) || $counts === []) {
        return false;
    }
    foreach ($counts as $n) {
        if ((int) $n !== 0) {
            return false;
        }
    }

    return true;
}

/**
 * Sidan har redan rader i vyn. En noll-cache som inte är bekräftad ska inte ritas.
 *
 * @param array<string, mixed> $bag
 * @return array<string, mixed>
 */
function flow_inkorg_counts_for_page(array $bag, int $listTotal): array
{
    if ($listTotal > 0 && flow_inkorg_counts_all_zero($bag) && empty($bag['settled'])) {
        $bag['counts'] = [];
        $bag['fresh'] = 0;
    }

    return $bag;
}

/** Förhandsrad i ärendelistan. Hård tvätt, utan att läsa andra mejl. */
function flow_inkorg_list_snippet(array $msg, int $len = 120): string
{
    $raw = (string) ($msg['body'] ?? '');
    if ($raw === '') {
        $raw = (string) ($msg['body_text'] ?? $msg['snippet'] ?? '');
    }
    if (function_exists('flow_inkorg_clean_for_level')) {
        $text = flow_inkorg_clean_for_level($raw, 'hård', (string) ($msg['from'] ?? ''));
    } else {
        $text = trim((string) (preg_replace('/\s+/u', ' ', strip_tags($raw)) ?? ''));
    }

    return flow_inkorg_snippet($text, $len);
}
