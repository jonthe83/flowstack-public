<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/dwd.php';

/**
 * Gmail-utskick (Mejlkonton PR7), flaggan. Själva sändningen (users.messages.send) är den privata metoden FlowGoogleMailProvider::transmit, som bara
 * deliver() når, efter flow_send_guard_gate. Av tills Jonathan sätter FLOW_GMAIL_SEND_ENABLED till true. Tills scannern (flow_send_guard_scan_transports)
 * känner igen Gmail-mönstret och GoogleMailProvider.php står i dess allowlista är flaggan av (se PR-texten, «Kräver Jonathans ja»).
 * Test: $GLOBALS['_FLOW_GMAIL_SEND_ON'] (bool) gäller bara i CLI och bara när HTTP är en fake (_FLOW_GOOGLE_HTTP_FAKE), aldrig mot riktiga Google.
 */

/** Bara Jonathan sätter true (efter att send_guard-scannern uppdaterats och riktigt prov mot en testdomän gjorts). */
const FLOW_GMAIL_SEND_ENABLED = false;

function flow_gmail_send_enabled(): bool
{
    $t = PHP_SAPI === 'cli' && is_callable($GLOBALS['_FLOW_GOOGLE_HTTP_FAKE'] ?? null) ? ($GLOBALS['_FLOW_GMAIL_SEND_ON'] ?? null) : null;

    return is_bool($t) ? $t : FLOW_GMAIL_SEND_ENABLED;
}
