<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * /api/mcp (Fas 1C): MCP (Model Context Protocol) Streamable HTTP ovanpå /api/v1. Ett POST med JSON-RPC 2.0 (enskilt eller batch),
 * svar som application/json. Ingen SSE, ingen session (stateless; Mcp-Session-Id utfärdas inte). GET ger 405.
 *
 * Auth, kundbindning, scopes, rate limit och audit är Fas 1A:s (flow_api_dispatch): 401 kommer före all tolkning av kroppen,
 * kunden kommer bara ur nyckeln. Verktygen anropar de registrerade REST-handlarna för /contacts, /inbox, /reminders, /orders,
 * /calendar, /esign och /mailings (flow_api_register) direkt, så validering, tenantfilter, 404 för annan kunds resurser och core-spärrar
 * är exakt desamma som i REST. Ingen logik dupliceras. Skicka finns bara som esign_send och mailings_send (write, uttrycklig bekräftelse,
 * core-flödets egna spärrar). Inga Fortnox-, SMS-, Swish- eller inställningsverktyg finns.
 *
 * Audit: dispatch loggar varje POST /mcp. Dessutom loggas varje verktygsanrop (även läsande) som POST /mcp/tools/<namn> med status,
 * användar-id, nyckelprefix och målets typ och id. Aldrig argument, resultat, namn, e-post eller personnummer.
 */

const FLOW_MCP_PROTOCOL_VERSION = '2025-06-18';
const FLOW_MCP_SERVER_VERSION = '1.0.0';
const FLOW_MCP_BATCH_MAX = 20;

/** @return array<string, mixed> */
function flow_mcp_id_schema(string $what): array
{
    return ['type' => ['string', 'integer'], 'description' => 'Id of the ' . $what . ' (as returned by the list/search tool).'];
}

/** Gemensamma listparametrar. @return array<string, array<string, mixed>> */
function flow_mcp_page_props(): array
{
    return [
        'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FLOW_API_LIMIT_MAX, 'description' => 'Page size, 1-' . FLOW_API_LIMIT_MAX . ' (default ' . FLOW_API_LIMIT_DEFAULT . ').'],
        'cursor' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Opaque cursor: pass meta.next_cursor from the previous page.'],
    ];
}

/**
 * Verktygsregistret. Varje verktyg pekar på en REST-rutt (metod + mönster) vars handler gör jobbet.
 * 'id' => true: argumentet id går till sökvägen, resten till query (GET) eller kropp (övrigt).
 * 'only' => lista: bara dessa argument skickas vidare.
 *
 * @return array<string, array<string, mixed>>
 */
function flow_mcp_tools(): array
{
    $address = [
        'type' => 'object',
        'description' => 'Postal address.',
        'properties' => [
            'street' => ['type' => 'string', 'maxLength' => 200],
            'postal_code' => ['type' => 'string', 'maxLength' => 10, 'description' => 'Five digits.'],
            'city' => ['type' => 'string', 'maxLength' => 100],
        ],
        'additionalProperties' => false,
    ];
    $contactFields = [
        'name' => ['type' => 'string', 'maxLength' => 200],
        'email' => ['type' => 'string', 'maxLength' => 254],
        'phone' => ['type' => 'string', 'maxLength' => 40],
        'address' => $address,
    ];
    $schema = static fn (array $props, array $required = []): array => [
        'type' => 'object',
        'properties' => $props === [] ? new stdClass() : $props,
        'required' => $required,
        'additionalProperties' => false,
    ];
    $calendarFields = [
        'customer' => ['type' => 'string', 'maxLength' => 200, 'description' => 'Customer or meeting heading.'],
        'assignees' => ['type' => 'array', 'maxItems' => 10, 'items' => ['type' => 'string', 'maxLength' => 100], 'description' => 'Who goes (names).'],
        'starts_at' => ['type' => 'string', 'maxLength' => 40, 'description' => 'YYYY-MM-DD HH:MM (Europe/Stockholm).'],
        'ends_at' => ['type' => 'string', 'maxLength' => 40],
        'job_type' => ['type' => 'string', 'maxLength' => 64],
        'notes' => ['type' => 'string', 'maxLength' => 4000],
        'email' => ['type' => 'string', 'maxLength' => 190],
        'phone' => ['type' => 'string', 'maxLength' => 40],
        'address' => ['type' => 'string', 'maxLength' => 250],
    ];
    $signersSchema = [
        'type' => 'array', 'maxItems' => 10, 'description' => 'Signers: name, email (required), phone, order, role signer|viewer, require_otp (needs phone).',
        'items' => [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string', 'maxLength' => 120],
                'email' => ['type' => 'string', 'maxLength' => 120],
                'phone' => ['type' => 'string', 'maxLength' => 40],
                'order' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                'role' => ['type' => 'string', 'enum' => ['signer', 'viewer']],
                'require_otp' => ['type' => 'boolean'],
            ],
            'required' => ['email'],
            'additionalProperties' => false,
        ],
    ];
    $mailingFields = [
        'name' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
        'subject' => ['type' => 'string', 'maxLength' => 180],
        'preheader' => ['type' => 'string', 'maxLength' => 180],
        'from_email' => ['type' => 'string', 'maxLength' => 190, 'description' => 'One of the company\'s allowed senders (default if empty).'],
        'scheduled_at' => ['type' => ['string', 'null'], 'maxLength' => 40, 'description' => 'YYYY-MM-DD HH:MM, or null to clear. Does not send by itself.'],
        'audience' => [
            'type' => 'object',
            'properties' => [
                'kind' => ['type' => 'string', 'enum' => ['all', 'company', 'product', 'custom']],
                'company' => ['type' => 'string', 'maxLength' => 40],
                'product' => ['type' => 'string', 'maxLength' => 40],
                'q' => ['type' => 'string', 'maxLength' => 40],
            ],
            'additionalProperties' => false,
        ],
        'blocks' => [
            'type' => 'array', 'maxItems' => 40, 'description' => 'Content blocks in order.',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'kind' => ['type' => 'string', 'enum' => ['text', 'image', 'button', 'divider']],
                    'body' => ['type' => 'string', 'maxLength' => 8000],
                    'href' => ['type' => 'string', 'maxLength' => 500, 'description' => 'https:// link (button, image).'],
                    'alt_text' => ['type' => 'string', 'maxLength' => 200],
                ],
                'required' => ['kind'],
                'additionalProperties' => false,
            ],
        ],
    ];
    $tools = [
        'contacts_search' => [
            'description' => 'Search or list the customers, i.e. contacts, in the key\'s company. q matches name, address, e-mail and phone.',
            'scope' => 'read', 'route' => ['GET', '/contacts'], 'target' => 'contact',
            'inputSchema' => $schema([
                'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Free-text search.'],
                'updated_since' => ['type' => 'string', 'maxLength' => 40, 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.'],
            ] + flow_mcp_page_props()),
        ],
        'contacts_get' => [
            'description' => 'Get one contact by id.',
            'scope' => 'read', 'route' => ['GET', '/contacts/{id}'], 'id' => true, 'target' => 'contact',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('contact')], ['id']),
        ],
        'contacts_create' => [
            'description' => 'Create a contact. Needs email, or address.street. A contact with the same e-mail or phone gives a duplicate error with existing_id (nothing is merged). Sends nothing.',
            'scope' => 'write', 'route' => ['POST', '/contacts'], 'target' => 'contact',
            'inputSchema' => $schema($contactFields),
        ],
        'contacts_update' => [
            'description' => 'Update fields on a contact. Only the given fields change.',
            'scope' => 'write', 'route' => ['PATCH', '/contacts/{id}'], 'id' => true, 'target' => 'contact',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('contact')] + $contactFields, ['id']),
        ],
        'inbox_list' => [
            'description' => 'List inbox cases (threads), newest first. Filter on status and category.',
            'scope' => 'read', 'route' => ['GET', '/inbox'], 'target' => 'inbox',
            'inputSchema' => $schema([
                'status' => ['type' => 'string', 'enum' => ['open', 'parked', 'closed']],
                'category' => ['type' => 'string', 'maxLength' => 60, 'description' => 'For example "Ny lead", "Service", "Information", "Order", "Skräp".'],
            ] + flow_mcp_page_props()),
        ],
        'inbox_get' => [
            'description' => 'Get one inbox case with its messages and internal notes. Attachments and reply drafts are never included.',
            'scope' => 'read', 'route' => ['GET', '/inbox/{id}'], 'id' => true, 'target' => 'inbox',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('inbox case')], ['id']),
        ],
        'inbox_update_status' => [
            'description' => 'Open or close an inbox case. Sends nothing and assigns nothing.',
            'scope' => 'write', 'route' => ['PATCH', '/inbox/{id}'], 'id' => true, 'target' => 'inbox',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('inbox case'), 'status' => ['type' => 'string', 'enum' => ['open', 'closed']]], ['id', 'status']),
        ],
        'inbox_add_note' => [
            'description' => 'Add an internal note to an inbox case. The note is internal only and is never sent to the customer.',
            'scope' => 'write', 'route' => ['POST', '/inbox/{id}/notes'], 'id' => true, 'target' => 'inbox',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('inbox case'), 'body' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000]], ['id', 'body']),
        ],
        'reminders_list' => [
            'description' => 'List reminders (tasks).',
            'scope' => 'read', 'route' => ['GET', '/reminders'], 'target' => 'reminder',
            'inputSchema' => $schema([
                'status' => ['type' => 'string', 'enum' => ['open', 'done']],
                'overdue' => ['type' => 'boolean'],
                'owner' => ['type' => 'string', 'maxLength' => 100],
                'contact_id' => ['type' => 'string', 'maxLength' => 64],
            ] + flow_mcp_page_props()),
        ],
        'reminders_get' => [
            'description' => 'Get one reminder (with note).',
            'scope' => 'read', 'route' => ['GET', '/reminders/{id}'], 'id' => true, 'target' => 'reminder',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('reminder')], ['id']),
        ],
        'reminders_create' => [
            'description' => 'Create a reminder. due_at is YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (Europe/Stockholm). Sends no e-mail or SMS.',
            'scope' => 'write', 'route' => ['POST', '/reminders'], 'target' => 'reminder',
            'inputSchema' => $schema([
                'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'due_at' => ['type' => 'string', 'maxLength' => 40],
                'note' => ['type' => 'string', 'maxLength' => 4000],
                'contact_id' => ['type' => 'string', 'maxLength' => 64, 'description' => 'An existing contact id.'],
            ], ['text']),
        ],
        'reminders_update' => [
            'description' => 'Change a reminder\'s text or due date, or mark it done/open.',
            'scope' => 'write', 'route' => ['PATCH', '/reminders/{id}'], 'id' => true, 'target' => 'reminder',
            'inputSchema' => $schema([
                'id' => flow_mcp_id_schema('reminder'),
                'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                'due_at' => ['type' => 'string', 'maxLength' => 40],
                'done' => ['type' => 'boolean'],
            ], ['id']),
        ],
        'orders_list' => [
            'description' => 'List orders, newest first.',
            'scope' => 'read', 'route' => ['GET', '/orders'], 'target' => 'order',
            'inputSchema' => $schema([
                'status' => ['type' => 'string', 'enum' => ['open', 'done']],
                'contact_id' => ['type' => 'string', 'maxLength' => 64],
            ] + flow_mcp_page_props()),
        ],
        'orders_get' => [
            'description' => 'Get one order with lines, totals and internal notes.',
            'scope' => 'read', 'route' => ['GET', '/orders/{id}'], 'id' => true, 'target' => 'order',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('order')], ['id']),
        ],
        'orders_update_status' => [
            'description' => 'Mark an order done or open again. Only sets the done flag: no invoice, payout, Fortnox call, e-mail or SMS.',
            'scope' => 'write', 'route' => ['PATCH', '/orders/{id}'], 'id' => true, 'target' => 'order', 'only' => ['status'],
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('order'), 'status' => ['type' => 'string', 'enum' => ['open', 'done']]], ['id', 'status']),
        ],
        'calendar_list' => [
            'description' => 'List calendar bookings (events), ordered by start time. Default window: today and 90 days ahead (max 366 days). Shows active bookings; status "cancelled" lists cancelled ones instead. Filter on text and job type.',
            'scope' => 'read', 'route' => ['GET', '/calendar'], 'target' => 'calendar',
            'inputSchema' => $schema([
                'from' => ['type' => 'string', 'maxLength' => 40, 'description' => 'YYYY-MM-DD or YYYY-MM-DD HH:MM:SS (default today).'],
                'to' => ['type' => 'string', 'maxLength' => 40, 'description' => 'End of window (default from + 90 days).'],
                'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Free-text search (customer, address, notes, assignees).'],
                'status' => ['type' => 'string', 'enum' => ['booked', 'cancelled']],
                'type' => ['type' => 'string', 'maxLength' => 64, 'description' => 'Job type.'],
            ] + flow_mcp_page_props()),
        ],
        'calendar_get' => [
            'description' => 'Get one calendar booking by id.',
            'scope' => 'read', 'route' => ['GET', '/calendar/{id}'], 'id' => true, 'target' => 'calendar',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('booking')], ['id']),
        ],
        'calendar_create' => [
            'description' => 'Create a calendar booking. Needs customer (or an existing contact_id), assignees and starts_at. Times are Europe/Stockholm, whole or half hours, at least one hour. Sends nothing to the customer.',
            'scope' => 'write', 'route' => ['POST', '/calendar'], 'target' => 'calendar',
            'inputSchema' => $schema($calendarFields + ['contact_id' => ['type' => 'string', 'maxLength' => 64, 'description' => 'An existing contact id.']], ['assignees', 'starts_at']),
        ],
        'calendar_update' => [
            'description' => 'Change a booking, or cancel it with status "cancelled". Bookings are never deleted. A cancelled booking cannot be changed.',
            'scope' => 'write', 'route' => ['PATCH', '/calendar/{id}'], 'id' => true, 'target' => 'calendar',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('booking'), 'status' => ['type' => 'string', 'enum' => ['cancelled']]] + $calendarFields, ['id']),
        ],
        'esign_list' => [
            'description' => 'List e-signing documents, newest first. Never includes signing links or tokens.',
            'scope' => 'read', 'route' => ['GET', '/esign'], 'target' => 'esign',
            'inputSchema' => $schema([
                'status' => ['type' => 'string', 'enum' => ['draft', 'sent', 'opened', 'partial', 'signed', 'declined', 'expired', 'revoked']],
                'q' => ['type' => 'string', 'maxLength' => 100],
            ] + flow_mcp_page_props()),
        ],
        'esign_templates_list' => [
            'description' => 'List the company\'s e-signing templates (id, name). Use the id as template_id in esign_create_draft.',
            'scope' => 'read', 'route' => ['GET', '/esign/templates'], 'target' => 'esign',
            'inputSchema' => $schema([]),
        ],
        'esign_get' => [
            'description' => 'Get one e-signing document with status and signers. Signing links, tokens and codes are never returned.',
            'scope' => 'read', 'route' => ['GET', '/esign/{id}'], 'id' => true, 'target' => 'esign',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('e-signing document')], ['id']),
        ],
        'esign_create_draft' => [
            'description' => 'Create an e-signing DRAFT from a PDF (pdf_base64, filename, signers) or from a template (template_id). Sends nothing: use esign_send for that.',
            'scope' => 'write', 'route' => ['POST', '/esign'], 'target' => 'esign',
            'inputSchema' => $schema([
                'pdf_base64' => ['type' => 'string', 'maxLength' => 900000, 'description' => 'PDF file, base64 (the request body is limited to 1 MB).'],
                'filename' => ['type' => 'string', 'maxLength' => 150],
                'template_id' => ['type' => 'integer', 'minimum' => 1],
                'title' => ['type' => 'string', 'maxLength' => 200],
                'message' => ['type' => 'string', 'maxLength' => 1000, 'description' => 'Message shown to the signer.'],
                'signers' => $signersSchema,
            ]),
        ],
        'esign_update_draft' => [
            'description' => 'Change the title, message or signers of an e-signing document that is still a draft. Sent documents give a conflict error.',
            'scope' => 'write', 'route' => ['PATCH', '/esign/{id}'], 'id' => true, 'target' => 'esign',
            'inputSchema' => $schema([
                'id' => flow_mcp_id_schema('e-signing document'),
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                'message' => ['type' => 'string', 'maxLength' => 1000],
                'signers' => $signersSchema,
            ], ['id']),
        ],
        'esign_send' => [
            'description' => 'SEND the e-signing invitation to the signers by e-mail. This really contacts the customer\'s signers: only call it when the user has asked to send this document. Needs confirm true.',
            'scope' => 'write', 'route' => ['POST', '/esign/{id}/send'], 'id' => true, 'target' => 'esign',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('e-signing document'), 'confirm' => ['type' => 'boolean', 'description' => 'Must be true.']], ['id', 'confirm']),
        ],
        'mailings_list' => [
            'description' => 'List mailings (newsletters/campaigns), newest first. Archived ones only with status archived.',
            'scope' => 'read', 'route' => ['GET', '/mailings'], 'target' => 'mailing',
            'inputSchema' => $schema([
                'status' => ['type' => 'string', 'enum' => ['draft', 'scheduled', 'sending', 'paused', 'stopped', 'cancelled', 'sent', 'archived']],
                'q' => ['type' => 'string', 'maxLength' => 100, 'description' => 'Matches name and subject.'],
            ] + flow_mcp_page_props()),
        ],
        'mailings_templates_list' => [
            'description' => 'List the company\'s saved mailing templates.',
            'scope' => 'read', 'route' => ['GET', '/mailings/templates'], 'target' => 'mailing',
            'inputSchema' => $schema([]),
        ],
        'mailings_get' => [
            'description' => 'Get one mailing with its content blocks, audience, status and statistics (sent, delivered, bounces, opens, clicks, unsubscribes). No recipient lists.',
            'scope' => 'read', 'route' => ['GET', '/mailings/{id}'], 'id' => true, 'target' => 'mailing',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('mailing')], ['id']),
        ],
        'mailings_create_draft' => [
            'description' => 'Create a mailing DRAFT (name, subject, content blocks, audience). Sends nothing: use mailings_send for that.',
            'scope' => 'write', 'route' => ['POST', '/mailings'], 'target' => 'mailing',
            'inputSchema' => $schema($mailingFields, ['name']),
        ],
        'mailings_update_draft' => [
            'description' => 'Change a mailing that is still a draft (not confirmed). blocks replaces all content blocks. Sent or confirmed mailings give a conflict error.',
            'scope' => 'write', 'route' => ['PATCH', '/mailings/{id}'], 'id' => true, 'target' => 'mailing',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('mailing')] + $mailingFields, ['id']),
        ],
        'mailings_send' => [
            'description' => 'SEND a mailing draft to its audience. This really e-mails many of the customer\'s recipients: only call it when the user has explicitly asked to send this mailing. Needs confirm "SKICKA". The normal safeguards apply (send switch, audience cap, admin threshold, already-sent check) and may refuse with a conflict error.',
            'scope' => 'write', 'route' => ['POST', '/mailings/{id}/send'], 'id' => true, 'target' => 'mailing',
            'inputSchema' => $schema(['id' => flow_mcp_id_schema('mailing'), 'confirm' => ['type' => 'string', 'enum' => ['SKICKA']]], ['id', 'confirm']),
        ],
    ];
    foreach ($tools as $name => &$t) {
        $t['name'] = $name;
        if (($t['inputSchema']['required'] ?? []) === []) {
            unset($t['inputSchema']['required']);
        }
    }
    unset($t);

    return $tools;
}

/** Verktygen som nyckeln får se och använda (skrivande kräver write). @param array<string, mixed> $ctx @return array<string, array<string, mixed>> */
function flow_mcp_visible_tools(array $ctx): array
{
    return array_filter(flow_mcp_tools(), static fn (array $t): bool => flow_api_has_scope($ctx, (string) $t['scope']));
}

/** Verktygsbeskrivning för tools/list. @param array<string, mixed> $t @return array<string, mixed> */
function flow_mcp_tool_listing(array $t): array
{
    $read = $t['scope'] === 'read';

    return [
        'name' => $t['name'],
        'description' => $t['description'],
        'inputSchema' => $t['inputSchema'],
        'annotations' => ['readOnlyHint' => $read, 'destructiveHint' => false, 'openWorldHint' => false],
    ];
}

/**
 * Minimal JSON Schema-kontroll (type, enum, min/maxLength, minimum/maximum, required, properties, additionalProperties:false).
 *
 * @param array<string, mixed> $schema
 * @param list<array{field: string, message: string}> $errors
 */
function flow_mcp_validate(array $schema, mixed $value, string $path, array &$errors): void
{
    $types = (array) ($schema['type'] ?? []);
    $ok = $types === [];
    foreach ($types as $type) {
        $ok = $ok || match ($type) {
            'object' => is_array($value) && ($value === [] || !array_is_list($value)),
            'string' => is_string($value),
            'integer' => is_int($value),
            'boolean' => is_bool($value),
            'array' => is_array($value) && array_is_list($value),
            'null' => $value === null,
            default => false,
        };
    }
    $field = $path === '' ? 'arguments' : $path;
    if (!$ok) {
        $errors[] = ['field' => $field, 'message' => 'Fel typ, förväntade ' . implode(' eller ', $types) . '.'];

        return;
    }
    if (isset($schema['enum']) && !in_array($value, $schema['enum'], true)) {
        $errors[] = ['field' => $field, 'message' => 'Måste vara ett av: ' . implode(', ', $schema['enum']) . '.'];
    }
    if (is_string($value)) {
        if (isset($schema['minLength']) && mb_strlen(trim($value)) < (int) $schema['minLength']) {
            $errors[] = ['field' => $field, 'message' => 'Får inte vara tomt.'];
        }
        if (isset($schema['maxLength']) && mb_strlen($value) > (int) $schema['maxLength']) {
            $errors[] = ['field' => $field, 'message' => 'Högst ' . (int) $schema['maxLength'] . ' tecken.'];
        }
    }
    if (is_int($value) && ((isset($schema['minimum']) && $value < $schema['minimum']) || (isset($schema['maximum']) && $value > $schema['maximum']))) {
        $errors[] = ['field' => $field, 'message' => 'Heltal mellan ' . ($schema['minimum'] ?? '-') . ' och ' . ($schema['maximum'] ?? '-') . '.'];
    }
    if (is_array($value) && array_is_list($value) && in_array('array', $types, true)) {
        if (isset($schema['maxItems']) && count($value) > (int) $schema['maxItems']) {
            $errors[] = ['field' => $field, 'message' => 'Högst ' . (int) $schema['maxItems'] . ' element.'];
        }
        foreach ($value as $i => $item) {
            flow_mcp_validate((array) ($schema['items'] ?? []), $item, ($path === '' ? '' : $path . '.') . $i, $errors);
        }
    }
    if (is_array($value) && in_array('object', $types, true)) {
        foreach ((array) ($schema['required'] ?? []) as $req) {
            if (!array_key_exists($req, $value)) {
                $errors[] = ['field' => ($path === '' ? '' : $path . '.') . $req, 'message' => 'Krävs.'];
            }
        }
        $props = (array) ($schema['properties'] ?? []);
        foreach ($value as $k => $v) {
            $sub = ($path === '' ? '' : $path . '.') . (string) $k;
            if (!isset($props[$k])) {
                if (($schema['additionalProperties'] ?? true) === false) {
                    $errors[] = ['field' => $sub, 'message' => 'Okänt eller skrivskyddat fält.'];
                }
                continue;
            }
            flow_mcp_validate((array) $props[$k], $v, $sub, $errors);
        }
    }
}

/** Resultatobjekt för tools/call. @param array<string, mixed> $payload @return array<string, mixed> */
function flow_mcp_tool_result(array $payload, bool $isError): array
{
    return [
        'content' => [['type' => 'text', 'text' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR)]],
        'structuredContent' => $payload,
        'isError' => $isError,
    ];
}

/**
 * Kör ett verktyg via REST-handlern. Returnerar [HTTP-liknande status, resultatobjekt, målets id].
 *
 * @param array<string, mixed> $ctx
 * @param array<string, mixed> $tool
 * @param array<string, mixed> $args
 * @return array{0: int, 1: array<string, mixed>, 2: string}
 */
function flow_mcp_run_tool(array $ctx, array $tool, array $args): array
{
    $err = static fn (int $status, string $code, string $message, array $fields = [], array $extra = []): array => [
        $status,
        flow_mcp_tool_result(['error' => array_filter(['code' => $code, 'message' => $message, 'fields' => $fields] + $extra, static fn ($v): bool => $v !== [])], true),
        '',
    ];
    $problems = [];
    flow_mcp_validate($tool['inputSchema'], $args, '', $problems);
    if ($problems !== []) {
        return $err(400, 'validation_error', 'Ogiltiga argument.', $problems);
    }
    $handler = null;
    foreach (flow_api_routes() as $r) {
        if ($r['method'] === $tool['route'][0] && $r['pattern'] === $tool['route'][1]) {
            $handler = $r['handler'];
            break;
        }
    }
    if ($handler === null) {
        return $err(503, 'unavailable', 'Verktyget är inte tillgängligt.');
    }
    $params = [];
    $targetId = '';
    if (!empty($tool['id'])) {
        $id = (string) $args['id'];
        unset($args['id']);
        $targetId = $id;
        if (preg_match('/\A[A-Za-z0-9_-]{1,64}\z/', $id) !== 1) {
            return $err(404, 'not_found', 'Resursen finns inte.');
        }
        $params['id'] = $id;
    }
    if (isset($tool['only'])) {
        $args = array_intersect_key($args, array_flip($tool['only']));
    }
    if ($tool['route'][0] === 'GET') {
        $query = [];
        foreach ($args as $k => $v) {
            $query[$k] = is_bool($v) ? ($v ? 'true' : 'false') : (string) $v;
        }
        $req = ['query' => $query, 'body' => null];
    } else {
        $req = ['query' => [], 'body' => $args];
    }
    try {
        $res = $handler($ctx, $params, $req);
    } catch (FlowApiException $e) {
        $res = flow_api_error($e->status, $e->errorCode, $e->getMessage(), $e->fields);
    } catch (Throwable $e) {
        error_log('api mcp: ' . get_class($e) . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        $res = flow_api_error(500, 'server_error', 'Något gick fel.');
    }
    if (isset($res['target']['id']) && (string) $res['target']['id'] !== '') {
        $targetId = (string) $res['target']['id'];
    }
    $status = (int) $res['status'];
    $body = (array) $res['body'];
    if ($status >= 400 || empty($body['ok'])) {
        return [$status, flow_mcp_tool_result(['error' => (array) ($body['error'] ?? ['code' => 'server_error', 'message' => 'Något gick fel.'])], true), $targetId];
    }
    $payload = ['data' => $body['data'] ?? null];
    if (isset($body['meta'])) {
        $payload['meta'] = $body['meta'];
    }

    return [$status, flow_mcp_tool_result($payload, false), $targetId];
}

/** @return array<string, mixed> */
function flow_mcp_error(mixed $id, int $code, string $message): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
}

/**
 * Ett JSON-RPC-meddelande. Null när inget svar ska skickas (notifikation eller klientens svar).
 *
 * @param array<string, mixed> $ctx
 * @return array<string, mixed>|null
 */
function flow_mcp_process(array $ctx, mixed $msg): ?array
{
    if (!is_array($msg) || $msg === [] || array_is_list($msg)) {
        return flow_mcp_error(null, -32600, 'Ogiltig request.');
    }
    $hasId = array_key_exists('id', $msg);
    $id = $msg['id'] ?? null;
    if (!array_key_exists('method', $msg) && (array_key_exists('result', $msg) || array_key_exists('error', $msg))) {
        return null; // svar från klienten på en serverbegäran: vi skickar inga, ta emot och släng
    }
    if (!$hasId) {
        return null; // notifikation (till exempel notifications/initialized): inget svar, även om envelopen är felaktig (JSON-RPC 2.0 §4)
    }
    $idOk = is_int($id) || is_string($id);
    if (($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($msg['method'] ?? null) || $msg['method'] === '' || !$idOk) {
        return flow_mcp_error($idOk ? $id : null, -32600, 'Ogiltig request.');
    }
    $params = $msg['params'] ?? [];
    if (!is_array($params) || ($params !== [] && array_is_list($params))) {
        return flow_mcp_error($id, -32602, 'params måste vara ett objekt.');
    }
    $ok = static fn (mixed $result): array => ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    switch ($msg['method']) {
        case 'initialize':
            if (!is_string($params['protocolVersion'] ?? null) || $params['protocolVersion'] === '') {
                return flow_mcp_error($id, -32602, 'params.protocolVersion krävs.');
            }

            return $ok([
                'protocolVersion' => FLOW_MCP_PROTOCOL_VERSION,
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'flowstack', 'version' => FLOW_MCP_SERVER_VERSION],
                'instructions' => 'Flowstack: contacts, inbox, reminders, orders, calendar, e-signing and mailings for the company of the API key. E-mail goes out only through esign_send and mailings_send, which you must call only when the user explicitly asks to send. The server never sends SMS and never calls Fortnox, Swish or settings.',
            ]);
        case 'notifications/initialized':
        case 'ping':
            return $ok(new stdClass());
        case 'tools/list':
            return $ok(['tools' => array_values(array_map('flow_mcp_tool_listing', flow_mcp_visible_tools($ctx)))]);
        case 'tools/call':
            $name = $params['name'] ?? null;
            $args = $params['arguments'] ?? [];
            if (!is_string($name) || $name === '') {
                return flow_mcp_error($id, -32602, 'params.name krävs.');
            }
            if (!is_array($args) || ($args !== [] && array_is_list($args))) {
                return flow_mcp_error($id, -32602, 'params.arguments måste vara ett objekt.');
            }
            $tool = flow_mcp_tools()[$name] ?? null;
            if ($tool === null) {
                flow_api_audit_log($ctx, 'POST', '/mcp/tools/unknown', 404);

                return flow_mcp_error($id, -32602, 'Okänt verktyg.');
            }
            if (!flow_api_has_scope($ctx, (string) $tool['scope'])) {
                $status = 403;
                $result = flow_mcp_tool_result(['error' => ['code' => 'insufficient_scope', 'message' => 'Nyckeln saknar behörigheten ' . $tool['scope'] . '.']], true);
                $targetId = '';
            } else {
                [$status, $result, $targetId] = flow_mcp_run_tool($ctx, $tool, $args);
            }
            flow_api_audit_log($ctx + ['target_type' => (string) $tool['target'], 'target_id' => $targetId], 'POST', '/mcp/tools/' . $name, $status);

            return $ok($result);
        default:
            return flow_mcp_error($id, -32601, 'Okänd metod.');
    }
}

/**
 * Hela kroppen: parse, enskilt eller batch. Statuskoder: 200 med svar, 202 utan kropp (bara notifikationer), 400 för -32700
 * och ogiltig request på envelope-nivå, 413 för för stor kropp.
 *
 * @param array<string, mixed> $ctx
 * @return array{status: int, body: mixed, headers: array<string, string>}
 */
function flow_mcp_handle(array $ctx, mixed $raw): array
{
    $reply = static fn (int $status, mixed $body): array => ['status' => $status, 'body' => $body, 'headers' => []];
    if (is_array($raw)) {
        $raw = (string) json_encode($raw); // tester och interna anrop kan ge redan avkodad kropp
    }
    $raw = (string) $raw;
    if (strlen($raw) > FLOW_API_RAW_BODY_MAX) {
        return $reply(413, flow_mcp_error(null, -32600, 'Kroppen är för stor.'));
    }
    $msg = json_decode($raw, true, 64);
    if ($msg === null && json_last_error() !== JSON_ERROR_NONE) {
        return $reply(400, flow_mcp_error(null, -32700, 'Felaktig JSON.'));
    }
    if (is_array($msg) && $msg !== [] && array_is_list($msg)) {
        if (count($msg) > FLOW_MCP_BATCH_MAX) {
            return $reply(400, flow_mcp_error(null, -32600, 'Högst ' . FLOW_MCP_BATCH_MAX . ' meddelanden per batch.'));
        }
        $out = [];
        foreach ($msg as $m) {
            $r = flow_mcp_process($ctx, $m);
            if ($r !== null) {
                $out[] = $r;
            }
        }

        return $out === [] ? $reply(202, null) : $reply(200, $out);
    }
    $r = flow_mcp_process($ctx, $msg);
    if ($r === null) {
        return $reply(202, null);
    }

    return $reply(($r['error']['code'] ?? 0) === -32600 ? 400 : 200, $r);
}

// Scope read: själva kanalen är öppen för alla nycklar, verktygen prövar read/write var för sig.
flow_api_register('POST', '/mcp', static fn (array $ctx, array $params, array $req): array => flow_mcp_handle($ctx, $req['body'] ?? ''), ['scope' => 'read']);
