<?php

declare(strict_types=1);

/**
 * Vy för ej länkade rader och vy byggd ur en kontakt.
 *
 * Flyttat oförändrat ur src/contacts_sole.php (filuppdelning, KOM-124). Laddas av fasaden src/contacts_sole.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kopian på raden. Används när länken saknas, så visningen inte blir tom.
 *
 * @param array<string, mixed> $row
 * @return array{linked:bool,missing:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}
 */
function flow_contacts_sole_unlinked_view(array $row): array
{
    $view = flow_contacts_sole_empty_view();
    $view['missing'] = true;
    $view['id'] = trim((string) ($row['contact_id'] ?? ''));
    $applicant = is_array($row['applicant'] ?? null) ? $row['applicant'] : [];
    $name = '';
    foreach (['huvudsokande', 'customer_name', 'name'] as $key) {
        $name = trim((string) ($row[$key] ?? ''));
        if ($name !== '') {
            break;
        }
    }
    if ($name === '') {
        $name = trim((string) ($applicant['name'] ?? ''));
    }
    $email = trim((string) ($row['email'] ?? ''));
    if ($email === '') {
        $email = trim((string) ($applicant['email'] ?? ''));
    }
    $phone = trim((string) ($row['phone'] ?? ''));
    if ($phone === '') {
        $phone = trim((string) ($applicant['phone'] ?? ''));
    }
    $street = trim((string) ($row['gata'] ?? $row['street'] ?? ''));
    $city = trim((string) ($row['ort'] ?? $row['city'] ?? ''));
    $postal = trim((string) ($row['postnummer'] ?? $row['postal'] ?? $row['postnr'] ?? ''));
    $address = trim((string) ($row['address'] ?? $row['huvudsokande_address'] ?? ''));
    if (($street === '' || $city === '' || $postal === '') && $address !== '' && function_exists('flow_address_parts')) {
        $parts = flow_address_parts($address);
        if ($street === '') {
            $street = trim((string) ($parts['street'] ?? ''));
            if ($street === '') {
                $street = $address;
            }
        }
        if ($city === '') {
            $city = trim((string) ($parts['city'] ?? ''));
        }
        if ($postal === '') {
            $postal = trim((string) ($parts['postal'] ?? ''));
        }
    } elseif ($street === '' && $address !== '') {
        $street = $address;
    }
    if (function_exists('flow_address_town')) {
        $city = flow_address_town($city);
    }
    if (function_exists('flow_kontakt_postal')) {
        $norm = flow_kontakt_postal($postal);
        if ($norm !== '') {
            $postal = $norm;
        }
    }
    $postalFmt = flow_contacts_sole_postal_fmt($postal);
    $tail = trim($postalFmt . ($city !== '' ? ' ' . $city : ''));
    if ($street !== '' && $tail !== '' && !str_contains($street, $tail)) {
        $display = $street . ', ' . $tail;
    } elseif ($street !== '') {
        $display = $street;
    } else {
        $display = $tail !== '' ? $tail : $address;
    }
    $view['name'] = $name;
    $view['email'] = $email;
    $view['phone'] = $phone;
    $view['street'] = $street;
    $view['postal'] = $postal;
    $view['postal_fmt'] = $postalFmt;
    $view['city'] = $city;
    $view['display'] = $display;

    return $view;
}

/**
 * @param array<string, mixed> $contact
 * @return array{linked:bool,missing:bool,id:string,name:string,email:string,phone:string,street:string,postal:string,postal_fmt:string,city:string,display:string}
 */
function flow_contacts_sole_view_from_contact(array $contact): array
{
    // Vyn beror på kontaktarrayen och på kundens ortlista (adressuppdelningen). Samma kontakt byggs två gånger per rad i sökningen (#1413).
    // Träff bara när den sparade arrayen är identisk (===). Utan id, eller med contact_id som pekar på en annan kontakt
    // (markören slås då upp via flow_kontakt_get, alltså utanför arrayen), cachas inget. Töms över 2000 poster.
    $id = trim((string) ($contact['id'] ?? ''));
    $other = trim((string) ($contact['contact_id'] ?? ''));
    if ($id === '' || ($other !== '' && $other !== $id)) {
        return flow_contacts_sole_view_from_contact_uncached($contact);
    }
    $key = (function_exists('flow_tenant_id') ? flow_tenant_id() : 0) . '|' . $id;
    $mem = &$GLOBALS['_FLOW_SOLE_VIEW_FROM_CONTACT'];
    if (!is_array($mem) || count($mem) > 2000) {
        $mem = [];
    }
    if (!isset($mem[$key]) || $mem[$key]['contact'] !== $contact) {
        $mem[$key] = ['contact' => $contact, 'view' => flow_contacts_sole_view_from_contact_uncached($contact)];
    }

    return $mem[$key]['view'];
}

function flow_contacts_sole_view_from_contact_reset(): void
{
    unset($GLOBALS['_FLOW_SOLE_VIEW_FROM_CONTACT']);
}

/**
 * @param array<string, mixed> $contact
 * @return array<string, mixed>
 */
function flow_contacts_sole_view_from_contact_uncached(array $contact): array
{
    $ownerEmails = flow_contacts_sole_contact_emails($contact);
    $name = flow_contacts_sole_best_owner_name($contact, $ownerEmails);
    $email = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    $phone = function_exists('flow_kontakt_row_phone') ? flow_kontakt_row_phone($contact) : '';
    $street = trim((string) ($contact['street'] ?? ''));
    $postal = function_exists('flow_kontakt_postal')
        ? flow_kontakt_postal((string) ($contact['postal_code'] ?? ''))
        : trim((string) ($contact['postal_code'] ?? ''));
    if ($postal === '') {
        foreach (['postnummer', 'postnr', 'postal', 'zip'] as $key) {
            $try = function_exists('flow_kontakt_postal')
                ? flow_kontakt_postal((string) ($contact[$key] ?? ''))
                : trim((string) ($contact[$key] ?? ''));
            if ($try !== '') {
                $postal = $try;
                break;
            }
        }
    }
    $city = function_exists('flow_address_town')
        ? flow_address_town((string) ($contact['city'] ?? ''))
        : trim((string) ($contact['city'] ?? ''));
    if ($city === '' && function_exists('flow_kontakt_city_name')) {
        $city = flow_kontakt_city_name((string) ($contact['city'] ?? ''));
    }
    if ($city === '') {
        foreach (['ort', 'postort'] as $key) {
            $try = trim((string) ($contact[$key] ?? ''));
            if ($try === '') {
                continue;
            }
            $city = function_exists('flow_address_town') ? flow_address_town($try) : $try;
            if ($city !== '') {
                break;
            }
        }
    }
    if ($street === '') {
        $street = trim((string) ($contact['gata'] ?? ''));
    }
    $regionLabel = '';
    if (function_exists('flow_kontakt_region_export_place')) {
        $exported = flow_kontakt_region_export_place(
            (string) ($contact['postal_code'] ?? $postal),
            (string) ($contact['city'] ?? $city),
            (string) ($contact['street'] ?? $street),
            $contact,
            false
        );
        if ($exported['placeholder']) {
            $postal = '';
            $city = '';
            $street = '';
            $regionLabel = $exported['label'];
        }
    }
    $rawAddress = $regionLabel !== '' ? '' : trim((string) ($contact['address'] ?? $contact['adress'] ?? ''));
    if ($rawAddress !== '' && ($street === '' || $postal === '' || $city === '')) {
        $parts = function_exists('flow_address_parts')
            ? flow_address_parts($rawAddress)
            : ['street' => $rawAddress, 'postal' => '', 'city' => ''];
        if ($street === '') {
            $street = trim((string) ($parts['street'] ?? ''));
            if ($street === '') {
                $street = $rawAddress;
            }
        }
        if ($postal === '') {
            $postal = function_exists('flow_kontakt_postal')
                ? flow_kontakt_postal((string) ($parts['postal'] ?? ''))
                : trim((string) ($parts['postal'] ?? ''));
        }
        if ($city === '') {
            $parsedCity = trim((string) ($parts['city'] ?? ''));
            $city = function_exists('flow_address_town') ? flow_address_town($parsedCity) : $parsedCity;
        }
    }
    if ($regionLabel === '' && function_exists('flow_kontakt_region_export_place')) {
        $exported = flow_kontakt_region_export_place($postal, $city, $street, $contact, false);
        if ($exported['placeholder']) {
            $postal = '';
            $city = '';
            $regionLabel = $exported['label'];
        }
    }
    $postalFmt = flow_contacts_sole_postal_fmt($postal);
    $tail = trim($postalFmt . ($city !== '' ? ' ' . $city : ''));
    if ($street !== '' && $tail !== '') {
        $display = $street . ', ' . $tail;
    } elseif ($street !== '') {
        $display = $street;
    } else {
        $display = $tail;
    }

    return [
        'linked' => true,
        'missing' => false,
        'id' => trim((string) ($contact['id'] ?? '')),
        'name' => $name,
        'email' => $email,
        'phone' => $phone,
        'street' => $street,
        'postal' => $postal,
        'postal_fmt' => $postalFmt,
        'city' => $city,
        'display' => $display,
        'region_label' => $regionLabel,
    ];
}
