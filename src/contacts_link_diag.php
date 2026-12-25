<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contacts_link_by_email.php';

/**
 * contacts.link_diag. Bara läsning. Id, lagringsnamn och orsakskoder.
 * Ingen e-post, inget namn, ingen telefon.
 *
 * För varje rad som contacts.sole_audit räknar som tom contact_id, och för
 * rader länken lägger i ett bolag som auditen utelämnar: var auditen läste,
 * var länken läste, om raden har e-post, kort sha256 av e-postnyckeln, om
 * nyckeln finns i e-postkatalogen, antal kontakter och deras bolag.
 *
 * För varje data.inkorg_contact_create-kandidat med dup_existing_email:
 * träffad kontakt, bolag, källfält och länkens dom för samma rad.
 */

require_once __DIR__ . '/inbox_link/DiagApi.php';
