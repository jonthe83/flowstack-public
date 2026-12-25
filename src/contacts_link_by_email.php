<?php

declare(strict_types=1);
require_once __DIR__ . '/contacts_maint/MaintRepository.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/contacts_sole_audit.php';
require_once __DIR__ . '/inkorg_contact_create.php';
require_once __DIR__ . '/contacts_strict.php';
require_once __DIR__ . '/lead_source.php';
require_once __DIR__ . '/inkorg_contacts.php';
require_once __DIR__ . '/inkorg_helpscout_import.php';

/**
 * contacts.link_by_email. dry=1 är standard.
 *
 * Sätter contact_id på rader som saknar den i inkorg_list och inkorg_threads.
 * Ärenden som data.inkorg_contact_create räknar som lead (Ny lead eller
 * lead_customer, med e-post eller telefon, inte raderade) redovisas som
 * inkorg_cases. Skrivningen går ändå till listan eller tråden.
 *
 * Länken sätts bara när radens normaliserade e-post är exakt lika med en
 * e-post hos exakt en kontakt i samma bolag. E-postkällan är samma som
 * data.inkorg_contact_create använder för dup_existing_email
 * (flow_inkorg_contact_create_email_directory): SQL, JSON-ägare och
 * contact_emails. Inget skapas, inget slås ihop och inget annat fält skrivs.
 * Skickade offerter, fakturor och mejlkopior rörs inte.
 *
 * Rader utan contact_id är samma mängd som contacts.sole_audit räknar.
 * Saknas bolag på tråden hämtas det från listradens company-kolumn, samma
 * ställe som inkorgens lista sparar bolaget sidan visar, eller från mejlboxen
 * när den pekar på ett bolag. Annars no_company, och raden länkas inte.
 * contact_id skrivs där sidan läser den: trådens row_json (threadsMap) och,
 * när samma id finns i listan utan länk, listans contact_id-kolumn och row_json.
 *
 * Osäkra rader lämnas. Orsak: ambiguous_email, no_email, no_match eller no_company.
 * Svaret är per bolag och tabell, med antal och id. Ingen e-post eller namn.
 * dry=0 skriver data/.private/contacts-link-by-email/<undo_id>.json
 * (flow_data_dir() är den privata katalogen).
 * contacts.link_by_email_undo är torr som standard och tar bort länken
 * bara på rader från den körningen som fortfarande är oförändrade.
 */

require_once __DIR__ . '/inbox_link/EmailApi.php';
