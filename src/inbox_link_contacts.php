<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/normalize.php';
require_once __DIR__ . '/contacts_sole_audit.php';
require_once __DIR__ . '/inkorg_contact_create.php';
require_once __DIR__ . '/inkorg_contacts.php';

/**
 * inbox.link_contacts. dry=1 är standard.
 *
 * Sätter contact_id på trådar som saknar länk, i inkorg_list och i trådens
 * metadata när båda finns. Parametern match är email (standard) eller
 * phone_address. email är oförändrat: e-posten är den inkorgen redan räknar
 * som kunden (flow_inkorg_party / flow_inkorg_resolve_thread_customer).
 * Plattformens och våra egna adresser räknas inte. Länken sätts bara när den
 * normaliserade adressen träffar exakt en kontakt i samma bolag. phone_address
 * gör samma e-poststeg först; saknas exakt en e-postträff prövas telefon
 * (leadtext eller inbox_lead_party, E.164) och därefter gata+postnummer.
 * Aldrig bara namn. Okänt match ger 400. Inget skapas, inget slås ihop och
 * kontakter ändras inte. Svaret har match_by per länk (email|phone|address).
 *
 * Trådar utan contact_id får stå kvar. De är inte fel.
 * dry=0 skriver en rad per ändring i inbox_link_contacts_undo, i en transaktion,
 * innan trådarna ändras. Den skrivningen kräver confirm:link. Annars 400
 * och inget skrivs, varken tråd eller ångerrad. dry=1 kräver inte confirm.
 * Ingen JSON-fil. undo=1, eller inbox.link_contacts_undo, är torr om dry
 * saknas eller är något annat än 0. Bara uttryckligt dry=0 skriver tillbaka
 * contact_id, och bara där den fortfarande är den som verktyget satte.
 * Okänt undo_id ger 404 även i torr körning. Första undo som skriver sätter
 * undone_at. Raderna ligger kvar. En andra undo mot samma undo_id ger 409
 * och rör inga trådar, även när den är torr. Undo kräver inte confirm.
 * Tomt gammalt värde blir tom sträng i kolumnen. I row_json tas nyckeln
 * contact_id bort när det gamla värdet är tomt.
 * Svaret har id och antal. Inga adresser och inga namn.
 */

require_once __DIR__ . '/inbox_link/LinkApi.php';
