<?php

declare(strict_types=1);

/**
 * Förhandsvisning av utskick: sökväg, dokument och lagring.
 *
 * Flyttat oförändrat ur src/inkorg.php (filuppdelning, KOM-124). Laddas av fasaden src/inkorg.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_inkorg_quote_preview_path(): string
{
    return flow_inkorg_dir() . '/quote-preview.json';
}

/**
 * Slot per tråd. Gamla dokument med bara thread+text räknas som den tråden.
 *
 * @param array<string, mixed> $d
 */
function flow_inkorg_quote_preview_doc_get(array $d, string $tid): string
{
    if ($tid === '') {
        return '';
    }
    $slots = is_array($d['by_thread'] ?? null) ? $d['by_thread'] : [];
    if (isset($slots[$tid]) && is_array($slots[$tid])) {
        return (string) ($slots[$tid]['text'] ?? '');
    }
    if ((string) ($d['thread'] ?? '') !== $tid) {
        return '';
    }

    return (string) ($d['text'] ?? '');
}

/** Tak på by_thread i quote-preview (ägarbeslut 22/11: äldsta ut, som rebook-log). */
const FLOW_QUOTE_PREVIEW_MAX_SLOTS = 2000;

/**
 * Sparar förhandsvisningen under tråd-id. Senaste sloten ligger kvar som thread/text/at.
 *
 * @param array<string, mixed> $d
 * @return array<string, mixed>
 */
function flow_inkorg_quote_preview_doc_put(array $d, string $tid, string $text): array
{
    $slots = is_array($d['by_thread'] ?? null) ? $d['by_thread'] : [];
    $oldTid = trim((string) ($d['thread'] ?? ''));
    if ($oldTid !== '' && !isset($slots[$oldTid])) {
        $slots[$oldTid] = [
            'text' => (string) ($d['text'] ?? ''),
            'at' => (string) ($d['at'] ?? ''),
        ];
    }
    $at = date('c');
    // Ut och in igen, så den nya sloten hamnar sist och de äldsta faller bort först.
    unset($slots[$tid]);
    $slots[$tid] = ['text' => $text, 'at' => $at];
    if (count($slots) > FLOW_QUOTE_PREVIEW_MAX_SLOTS) {
        $slots = array_slice($slots, -FLOW_QUOTE_PREVIEW_MAX_SLOTS, null, true);
    }
    $d['by_thread'] = $slots;
    $d['thread'] = $tid;
    $d['text'] = $text;
    $d['at'] = $at;

    return $d;
}
