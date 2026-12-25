<?php

declare(strict_types=1);

/**
 * Skapaflödet: förberedelse, visning, åtgärd och flash.
 *
 * Flyttat oförändrat ur src/reminders.php (filuppdelning, KOM-124). Laddas av fasaden src/reminders.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Ärende och kontakt fyller kundfälten från Kontakter och rubriken som leadflödet.
 * Finns påminnelsen redan lämnas den tillbaka. Ingen offert och inget mejl.
 *
 * @param array<string, mixed> $input
 * @return array<string, mixed>
 */
function flow_reminder_create_prepare(FlowStore $store, array $input): array
{
    unset($GLOBALS['_FLOW_REMINDER_NO_CONTACT']); // flaggan gäller bara detta skapande, inte nästa i samma process
    $threadId = trim((string) ($input['thread_id'] ?? ''));
    $fromContact = (string) ($input['from_contact'] ?? '') === '1';
    $fromCase = (string) ($input['from_case'] ?? '') === '1';
    if ($fromCase && $threadId === '') {
        throw new InvalidArgumentException('Ärendet saknas.');
    }
    if ($threadId !== '') {
        $existing = flow_reminder_case_existing($threadId);
        if (is_array($existing)) {
            $input['_existing'] = flow_reminder_case_reuse($store, $existing, $threadId);

            return $input;
        }
    }
    if (!$fromContact && !$fromCase) {
        return $input;
    }
    $contact = null;
    $company = '';
    if ($fromContact) {
        $cid = trim((string) ($input['contact_id'] ?? ''));
        $contact = $cid !== '' ? flow_reminder_contacts()->get($cid) : null;
        if (!is_array($contact)) {
            throw new InvalidArgumentException('Kontakten saknas.');
        }
        $company = flow_normalize_company($contact['company'] ?? null) ?? '';
    } else {
        $bundle = flow_reminder_case_bundle($threadId);
        $contact = flow_reminder_case_contact($bundle);
        if (is_array($contact) && !flow_reminder_case_contact_matches($contact, flow_reminder_case_thread_customer($bundle), flow_reminder_case_has_sender($bundle))) {
            $contact = null;
        }
        if (!is_array($contact)) {
            try {
                $contact = flow_reminder_case_link_contact($threadId, $bundle, $input);
            } catch (Throwable $e) {
                $contact = null;
                if (!$e instanceof InvalidArgumentException && function_exists('flow_log_app_error')) {
                    try {
                        flow_log_app_error('lead', 'kontakt kunde inte skapas vid manuell påminnelse skäl=undantag:' . preg_replace('/[^A-Za-z0-9_]/', '', (new ReflectionClass($e))->getShortName()), ['skip_request' => true, 'dedupe_seconds' => 3600]);
                    } catch (Throwable) {
                    }
                }
            }
        }
        if (!is_array($contact)) {
            // Okänd tråd eller CONTACTS_STRICT (kräver kontakt): det gamla avslaget gäller. Annars sparas påminnelsen utan kontakt.
            if (!flow_inkorg_thread_stored($threadId) || (function_exists('flow_contacts_strict_active') && flow_contacts_strict_active())) {
                throw new InvalidArgumentException('Kontakten saknas.');
            }

            return flow_reminder_case_without_contact($input, $threadId, $bundle);
        }
        $company = flow_normalize_company($bundle['company'] ?? null) ?? '';
        if ($company === '' && function_exists('flow_inkorg_thread_company')) {
            $company = flow_normalize_company(flow_inkorg_thread_company($bundle)) ?? '';
        }
    }
    if ($company === '') {
        $company = flow_normalize_company($input['company'] ?? null) ?? flow_selected_company();
    }
    $input['company'] = $company;
    if (flow_reminder_who_text($input) === '') {
        $who = '';
        if ($fromCase) {
            $who = flow_reminder_case_assignee(flow_reminder_case_bundle($threadId), $company);
        }
        if ($who === '') {
            $me = flow_reminder_who_me_name($company);
            $who = $me ?? '';
        }
        if ($who !== '') {
            $input['who'] = $who;
        }
    }
    $snap = $fromCase && isset($bundle)
        ? flow_reminder_case_fields($bundle, $contact, true)
        : flow_reminder_contact_snapshot($contact);
    if ($snap['contact_id'] === '') {
        throw new InvalidArgumentException('Kontakten saknas.');
    }
    $person = $snap['name'] !== '' ? $snap['name'] : ($snap['email'] !== '' ? $snap['email'] : $snap['address']);
    if ($person === '' && $fromCase) {
        $person = flow_reminder_case_label($input, $threadId, $bundle)['label'];
    } elseif ($person === '') {
        throw new InvalidArgumentException('Skriv ett namn.');
    }
    $code = flow_reminder_product_code((string) ($input['product'] ?? ''));
    $input['contact_id'] = $snap['contact_id'];
    $input['product'] = $code;
    $input['title'] = $person . ' – ' . flow_reminder_product_label($code);
    $input['customer'] = '';
    $input['customer_name'] = '';
    $input['email'] = '';
    $input['phone'] = '';
    $input['address'] = '';
    $input['ort'] = '';
    $input['postal'] = '';

    return $input;
}

/**
 * Etikett för en påminnelse från ett ärende utan kunduppgifter: ifyllt namn, e-postens lokaldel, avsändarens visningsnamn,
 * ämnet. Aldrig en tom rad eller en fältetikett.
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $bundle
 * @return array{label:string,is_subject:bool,is_name:bool}
 */
function flow_reminder_case_label(array $input, string $threadId, array $bundle): array
{
    $cust = flow_reminder_case_thread_customer($bundle);
    $hint = [
        'name' => trim((string) ($input['customer'] ?? '')) !== '' ? trim((string) $input['customer']) : $cust['name'],
        'email' => trim((string) ($input['email'] ?? '')) !== '' ? trim((string) $input['email']) : $cust['email'],
    ];
    $sender = flow_reminder_case_sender_lookup([$threadId])[$threadId] ?? [];
    if (trim((string) ($sender['subject'] ?? '')) === '') {
        $sender['subject'] = (string) ($bundle['subject'] ?? '');
    }

    return function_exists('flow_lead_contact_fail_label')
        ? flow_lead_contact_fail_label($hint, $sender)
        : ['label' => 'Okänd avsändare', 'is_subject' => false, 'is_name' => false];
}

/**
 * Ärendet går inte att koppla till en kontakt: påminnelsen sparas ändå, utan kontakt, med etikett från avsändaren.
 * Ingen felpåminnelse och inget avslag; flash säger vad som saknas (flow_reminder_create_flash).
 *
 * @param array<string, mixed> $input
 * @param array<string, mixed> $bundle
 * @return array<string, mixed>
 */
function flow_reminder_case_without_contact(array $input, string $threadId, array $bundle): array
{
    $label = flow_reminder_case_label($input, $threadId, $bundle);
    $company = flow_normalize_company($bundle['company'] ?? null) ?? flow_normalize_company($input['company'] ?? null) ?? flow_selected_company();
    $input['company'] = $company;
    if (flow_reminder_who_text($input) === '') {
        $who = flow_reminder_case_assignee($bundle, $company);
        if ($who !== '') {
            $input['who'] = $who;
        }
    }
    $code = flow_reminder_product_code((string) ($input['product'] ?? ''));
    $input['product'] = $code;
    $input['title'] = $label['label'] . ' – ' . flow_reminder_product_label($code);
    if (trim((string) ($input['customer'] ?? '')) === '' && !empty($label['is_name'])) {
        $input['customer'] = $label['label'];
    }
    $GLOBALS['_FLOW_REMINDER_NO_CONTACT'] = true;

    return $input;
}

/**
 * Raden från insert bär inte kundnamnet när det ligger på kontakten (customer_name null).
 * Målas den som listan och kortet (flow_reminder_card_payload), så svaret och raden får namnet direkt.
 *
 * @return array<string, mixed>
 */
function flow_reminder_create_show(FlowStore $store, array $row): array
{
    flow_reminder_preload_contacts([$row]);
    if (function_exists('flow_contacts_sole') && flow_contacts_sole() && function_exists('flow_contacts_sole_paint_reminder')) {
        $row = flow_contacts_sole_paint_reminder($row);
    }
    $GLOBALS['_FLOW_REMINDER_SHOWN'] = flow_filter_reminders(
        [$row],
        flow_reminder_view(),
        flow_reminder_tag_filter(),
        trim((string) ($_GET['q'] ?? ''))
    ) !== [];
    $GLOBALS['_FLOW_REMINDER_COUNTS'] = flow_reminder_view_counts($store);
    foreach (flow_reminder_saved_query($row) as $key => $value) {
        if ($value === null || $value === '') {
            unset($_GET[$key]);
        } else {
            $_GET[$key] = (string) $value;
        }
    }

    return $row;
}

function flow_reminder_create_action(FlowStore $store, array $input, ?bool $bot = null): array
{
    if ($bot === null) {
        $bot = flow_reminder_bot_request($input);
    }
    $input = flow_reminder_create_prepare($store, $input);
    if (isset($input['_existing']) && is_array($input['_existing'])) {
        $row = $input['_existing'];
        $existingTid = trim((string) ($input['thread_id'] ?? ''));
        if ($existingTid !== '' && (string) ($input['from_case'] ?? '') === '1' && function_exists('flow_lead_contact_fail_supersede')) {
            try {
                flow_lead_contact_fail_supersede($existingTid, (int) ($row['id'] ?? 0));
            } catch (Throwable) {
            }
        }
        if (!$bot) {
            $row = flow_reminder_create_show($store, $row);
        }

        return $row;
    }

    $title = trim((string) ($input['title'] ?? ''));
    $nameKeys = ['name', 'namn', 'customer', 'customer_name'];
    $name = flow_reminder_input_text($input, $nameKeys);
    if (flow_reminder_placeholder_name($title) || flow_reminder_placeholder_name($name)) {
        throw new InvalidArgumentException('Skriv ett riktigt namn.');
    }

    if ($bot) {
        if ($name === '' && !flow_reminder_has_input($input, $nameKeys) && $title !== '') {
            $name = $title;
        }
        if ($name === '') {
            throw new InvalidArgumentException('Skriv ett namn.');
        }
        if ($title === '') {
            $title = $name;
        }
    } elseif ($title === '') {
        throw new InvalidArgumentException('Skriv en påminnelse.');
    }

    $companyRaw = flow_reminder_input_text($input, ['company', 'bolag', 'co']);
    $company = null;
    if ($companyRaw !== '') {
        $company = flow_normalize_company($companyRaw);
        if ($company === null) {
            throw new InvalidArgumentException('Okänt bolag.');
        }
    }

    $who = flow_reminder_who_text($input);
    $parts = flow_reminder_who_parts($who);
    if ($company === null && $parts !== []) {
        $company = flow_infer_company_from_names($parts);
    }
    $company = $company ?? flow_selected_company();
    $assignees = $parts === [] ? [] : flow_parse_assignees($parts, $company);
    if ($parts !== []) {
        $unique = [];
        foreach ($parts as $part) {
            $key = function_exists('mb_strtolower') ? mb_strtolower($part, 'UTF-8') : strtolower($part);
            $unique[$key] = true;
        }
        if (count($assignees) !== count($unique)) {
            throw new InvalidArgumentException('Okänd ansvarig.');
        }
    }

    $phone = null;
    foreach (['phone', 'telefon', 'tel', 'mobil'] as $key) {
        if (array_key_exists($key, $input) && !is_array($input[$key])) {
            $phone = $input[$key];
            break;
        }
    }
    $email = flow_reminder_input_text($input, ['email', 'e-post', 'epost', 'mail']);
    $address = flow_reminder_input_text($input, ['address', 'adress']);
    $note = flow_reminder_input_text($input, ['note', 'notes', 'comment', 'kommentar', 'anteckning']);
    $tags = $input['tags'] ?? $input['taggar'] ?? [];

    $details = [
        'customer' => $name,
        'email' => $email,
        'phone' => $phone,
        'address' => $address,
        'notes' => $note,
        'who' => $assignees !== [] ? flow_assignees_join($assignees) : '',
        'company' => $company,
        'tags' => $tags,
    ];
    if (array_key_exists('flagged', $input)) {
        $details['flagged'] = $input['flagged'];
    }
    if (!empty($input['webshop_order'])) {
        $details['webshop_order'] = true;
    }
    if (!$bot) {
        $details['lookup'] = false;
    }
    $details = array_merge($details, flow_reminder_hs_payload_fields($input));
    $threadId = trim((string) ($input['thread_id'] ?? ''));
    if ($threadId !== '') {
        $details['thread_id'] = $threadId;
    }
    $contactId = trim((string) ($input['contact_id'] ?? ''));
    if ($contactId !== '') {
        $details['contact_id'] = $contactId;
    }
    $postal = flow_reminder_input_text($input, ['postal', 'postnummer']);
    $ort = flow_reminder_input_text($input, ['ort', 'city']);
    if ($postal !== '') {
        $details['postal'] = $postal;
    }
    if ($ort !== '') {
        $details['ort'] = $ort;
    }

    $row = flow_create_reminder(
        $store,
        $title,
        flow_reminder_due_from_create($input, $bot),
        $note !== '' ? $note : null,
        null,
        $details
    );
    if ($threadId !== '' && is_array($row) && function_exists('flow_lead_reminder_append')) {
        $linked = flow_lead_reminder_append($row, $threadId);
        if (is_array($linked)) {
            $row = $linked;
        }
    }
    if ($threadId !== '' && is_array($row) && (string) ($input['from_case'] ?? '') === '1' && function_exists('flow_lead_contact_fail_supersede')) {
        try {
            flow_lead_contact_fail_supersede($threadId, (int) ($row['id'] ?? 0));
        } catch (Throwable) {
        }
    }
    if (!$bot && is_array($row)) {
        $row = flow_reminder_create_show($store, $row);
    }
    return $row;
}

/**
 * Adressen tillbaka efter «Sparad». Raden öppnas och filtret vidgas så den finns i listan.
 *
 * @param array<string, mixed> $row
 * @return array{open:?int,co:string,who:string,v:string,tag:string,q:string}
 */
function flow_reminder_saved_query(array $row): array
{
    $id = (int) ($row['id'] ?? 0);
    $company = flow_reminder_company($row);
    $who = flow_reminder_who_current($row);
    $view = flow_reminder_open_tab($row);
    $tags = flow_parse_tags($row['tags'] ?? []);
    $tagFilter = flow_reminder_tag_filter();
    $tag = flow_reminder_tag_query($tagFilter);
    if (flow_filter_reminders([$row], $view, $tagFilter, '') === []) {
        $tag = $tags[0] ?? 'all';
    }
    return [
        'open' => $id > 0 ? $id : null,
        'co' => $company,
        'who' => $who !== '' ? $who : 'all',
        'v' => $view,
        'tag' => $tag,
        'q' => '',
    ];
}

/** Tråden som POST:ades när påminnelsen skapades från inkorgen. */
function flow_reminder_create_from_thread(): bool
{
    return trim((string) ($_POST['thread_id'] ?? '')) !== '';
}

/**
 * Stängt ärende att öppna igen. Föredrar tråden som påminnelsen skapades från.
 *
 * @return string
 */
function flow_reminder_create_closed_tid(): string
{
    if (!flow_reminder_create_from_thread()) {
        return '';
    }
    $closed = $GLOBALS['_FLOW_REMINDER_CLOSED_THREADS'] ?? [];
    if (!is_array($closed) || $closed === []) {
        return '';
    }
    $from = trim((string) ($_POST['thread_id'] ?? ''));
    if ($from !== '' && in_array($from, $closed, true)) {
        return $from;
    }
    $first = trim((string) ($closed[0] ?? ''));

    return $first;
}

/** @param array<string, mixed> $row */
function flow_reminder_create_flash(array $row): string
{
    $base = !empty($row['reused']) ? 'Befintlig påminnelse.' : 'Sparad.';
    if (!empty($GLOBALS['_FLOW_REMINDER_NO_CONTACT']) && trim((string) ($row['contact_id'] ?? '')) === '') {
        $base .= ' Kontaktuppgifter saknas, lägg till namn, e-post eller telefon för att skapa en kontakt.';
    }
    if (flow_reminder_create_closed_tid() === '') {
        return $base;
    }

    return $base . ' Ärendet stängt.';
}

/**
 * Returadress efter skapa, med flash och ev. stängt ärende.
 *
 * @param array<string, mixed> $row
 * @return array<string, mixed>
 */
function flow_reminder_create_query_extra(array $row): array
{
    $extra = flow_reminder_saved_query($row);
    $extra['flash'] = flow_reminder_create_flash($row);
    $tid = flow_reminder_create_closed_tid();
    if ($tid !== '') {
        $extra['stangd'] = $tid;
    }

    return $extra;
}
