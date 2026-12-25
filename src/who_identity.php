<?php

declare(strict_types=1);

/**
 * Vem är inloggad? (för förvalet på Påminnelser och Ordrar)
 *
 * Bara inloggningen. Egen e-post i personregistret, eller en personlig kod vars
 * prefix (saml, samw, eller ett unikt förnamn) sparats mot fingeravtrycket.
 * Den delade kampanjkoden är ingen person: Mina visar Alla, utan fråga.
 * Gamla webbläsarval och who-picks styr inte listan.
 *
 * Diagnos (tillfällig): varje inloggad sidladdning av Påminnelser/Ordrar skrivs till
 * data/.private/who-diag.jsonl med kakformat, fp (inte hemligt), person och vilket
 * personfilter som gällde och varför. Inga koder, inga hashar. Sparas i 3 dygn.
 */

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/users/IdentityDomain.php';
require_once __DIR__ . '/users/UsersPage.php';
