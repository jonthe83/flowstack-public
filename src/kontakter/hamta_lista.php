<?php

declare(strict_types=1);

/**
 * Hämtning av kontakt, sidadress och kortbudget.
 *
 * Flyttat oförändrat ur src/kontakter.php (filuppdelning, KOM-124). Laddas av fasaden src/kontakter.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

function flow_kontakt_fetch(string $id): ?array
{
    $sql = function_exists('flow_kontakter_pdo_store') ? flow_kontakter_pdo_store() : null;
    if ($sql instanceof FlowPdoContactStore) {
        $row = $sql->get($id);
        return is_array($row) ? $row : null;
    }
    $id = trim($id);
    if ($id === '') {
        return null;
    }
    $row = flow_kontakter_load()[$id] ?? null;
    return is_array($row) ? $row : null;
}

function flow_kontakt_get(string $id): ?array
{
    $row = flow_kontakt_fetch($id);
    if (!is_array($row)) {
        return null;
    }
    if (function_exists('flow_record_company_allowed') && !flow_record_company_allowed($row['company'] ?? null)) {
        return null;
    }

    return $row;
}

/** Länk till registret. Finns contact_id öppnas den kontakten, annars söks e-posten. */
function flow_kontakt_page_url(string $contactId = '', string $email = ''): string
{
    $contactId = trim($contactId);
    if ($contactId !== '' && flow_kontakt_get($contactId) !== null) {
        return flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'id' => $contactId]));
    }
    $email = trim($email);
    if ($email !== '') {
        return flow_url('index.php?' . http_build_query(['p' => 'kontakter', 'q' => $email]));
    }
    return flow_url('index.php?p=kontakter');
}

const FLOW_KONTAKT_PAGE = 50;

/** Synliga kopplingar på ett kort. Resten räknas, men hämtas inte. */
const FLOW_KONTAKT_LINK_CAP = 24;

/**
 * Kortet får inte äta hela skripttiden. 0,7 s till länkar och ärenden,
 * sedan ritas det som hunnit läsas.
 */
function flow_kontakt_card_budget_begin(float $seconds = 0.7): void
{
    $GLOBALS['_FLOW_KONTAKT_CARD_DEADLINE'] = microtime(true) + max(0.05, $seconds);
}

function flow_kontakt_card_budget_hit(): bool
{
    $deadline = $GLOBALS['_FLOW_KONTAKT_CARD_DEADLINE'] ?? null;

    return is_float($deadline) && microtime(true) >= $deadline;
}
