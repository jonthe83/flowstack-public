<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CustomerDomain.php';

/**
 * Sidan och hooken för kunder. Anropar domänen, inte repositoryt.
 * Inget utskick.
 */

/**
 * contacts.customers_contact_key. dry=1 är standard.
 *
 * Ger customers en egen nyckel mot kontakten (customers.contact_id), så en bokning hittar sin
 * kund via kontakten och inte via namnet. En kund får contact_id när alla dess bokningar med
 * contact_id pekar på exakt en kontakt och ingen annan kund pekar på samma. Platshållarkunden
 * (·) och kunder utan bokningar lämnas.
 *
 * dry=0: kolumnen läggs till om den saknas, backup (id och föregående contact_id, inga namn)
 * skrivs till data/.private/customers-contact-key/<batch>.json 0600 med <batch>.sha256.
 * customers och bookings låses, planen läses om och jämförs; ändrades något: 409.
 * Markeringen customers_contact_key sätts sist. En ny körning med samma läge gör inget.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_customers_contact_key(array $input, ?FlowStore $store = null): array
{
    return flow_customer_domain_contact_key($input, $store);
}

/**
 * contacts.customers_contact_key_undo: batch_id, dry=1 standard, kontrollerar sha256,
 * lägger tillbaka föregående värde bara där värdet är oförändrat, tar bort kolumnen om
 * batchen lade till den och den är tom, och tar bort markeringen.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_customers_contact_key_undo(array $input, ?FlowStore $store = null): array
{
    return flow_customer_domain_contact_key_undo($input, $store);
}

/**
 * Kunden för en kontakt: findCustomerByContact när nyckeln finns, annars platshållaren.
 * Med markeringen skapas en egen kund per kontakt. Namnet i tabellen är bara ett id;
 * det som visas är kontaktens namn. Hitta/skapa är atomisk via det unika kundnamnet.
 *
 * @return array<string, mixed>
 */
function flow_customer_for_contact(FlowStore $store, string $contactId): array
{
    return flow_customer_domain_for_contact($store, $contactId);
}

/** @return array<string, mixed> */
function flow_find_or_create_customer(FlowStore $store, string $name): array
{
    return flow_customer_domain_find_or_create($store, $name);
}

/** @return list<array<string, mixed>> */
function flow_customers(FlowStore $store): array
{
    return flow_customer_domain_list($store);
}
