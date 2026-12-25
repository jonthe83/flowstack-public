<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Nytt ärende (ersätter Nytt mejl). Dialogen skapar ett ärende med en mottagare, ämne och text.
 * Texten blir intern anteckning (förval). Bara vid uttryckligt val kind=reply skickas den till kunden,
 * via den vanliga svarsvägen flow_inkorg_send_in_thread (samma grindar och send_guard), se flow_inkorg_case_new_text.
 */

/**
 * Avsändarval i dialogen: bolag eller «ses:<adress>». SES-adressen måste vara tenantens egen och hör till användarens bolag.
 * Bolaget måste ligga i användarens compose-bolag och vara manuellt (inte skrivskyddat).
 *
 * @return array{company: string, ses_from: string}
 */
function flow_inkorg_compose_resolve_from(string $rawCompany): array
{
    require_once dirname(__DIR__) . '/ses_outbound.php'; // laddas först när SES-val används
    $sesFrom = '';
    if (str_starts_with($rawCompany, 'ses:')) {
        $sesFrom = strtolower(trim(substr($rawCompany, 4)));
        $map = flow_ses_outbound_tenant_sender_map();
        $own = flow_inkorg_compose_companies();
        // Okänd adress, eller adress som hör till ett annat bolag än användarens: nekas.
        if ($sesFrom === '' || !isset($map[$sesFrom]) || ($map[$sesFrom] !== '' && !in_array($map[$sesFrom], $own, true))) {
            throw new InvalidArgumentException('Du kan bara skicka från ditt bolags adresser.');
        }
        // Bolag för behörighet: adressens bolag, utan eget bolag den valda brevlådan.
        $rawCompany = $map[$sesFrom] !== '' ? $map[$sesFrom] : flow_inkorg_box();
    }
    $company = flow_company_pick($rawCompany);
    if (!in_array($company, flow_inkorg_compose_companies(), true)) {
        throw new InvalidArgumentException('Du kan bara skapa ärenden för ditt bolag.');
    }
    if (!flow_inkorg_company_manual($company)) {
        throw new FlowInkorgWriteException('Det här bolaget är skrivskyddat.');
    }

    return ['company' => $company, 'ses_from' => $sesFrom];
}

/** Kontaktens alla e-postadresser (gemener). */
function flow_inkorg_contact_emails(array $contact): array
{
    $out = [];
    $all = function_exists('flow_kontakt_row_emails') ? flow_kontakt_row_emails($contact) : [];
    $all[] = function_exists('flow_kontakt_row_email') ? flow_kontakt_row_email($contact) : '';
    foreach ($all as $e) {
        $e = mb_strtolower(trim((string) $e));
        if ($e !== '' && !in_array($e, $out, true)) {
            $out[] = $e;
        }
    }

    return $out;
}

/**
 * Nytt ärendes egna fält (manual_to, manual_from, manual_first). Trådraden är en projektion utan dem, så de läses ur trådmeta.
 *
 * @param array<string, mixed> $t
 * @return array{to: string, from: string, first: bool}
 */
function flow_inkorg_manual_meta(array $t): array
{
    $id = (string) ($t['id'] ?? '');
    $meta = $id !== '' ? flow_inkorg_thread_meta($id) : [];
    $to = mb_strtolower(trim((string) ($meta['manual_to'] ?? '')));
    $to = $to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL) !== false ? $to : '';

    return ['to' => $to, 'from' => $to !== '' ? strtolower(trim((string) ($meta['manual_from'] ?? ''))) : '', 'first' => $to !== '' && !empty($meta['manual_first'])];
}

/**
 * Mottagaren som sattes när ärendet skapades (manual_to), omvaliderad. Tom när tråden inte är ett Nytt ärende.
 * Används av både flow_inkorg_send_in_thread och flow_inkorg_reply_recipient.
 *
 * @param array<string, mixed> $t
 */
function flow_inkorg_manual_to(array $t): string
{
    return flow_inkorg_manual_meta($t)['to'];
}

/**
 * Nytt ärende: är posten vår egen (ärendets första post, vår utgående post eller en av tenantens avsändaradresser)?
 * Då är den aldrig mottagare vid nästa sändning; mottagaren blir kundens senare svar, annars manual_to.
 * Alltid false i vanliga trådar (de beter sig som förut).
 *
 * @param array<string, mixed> $m
 * @param array{to: string, from: string, first: bool} $manual flow_inkorg_manual_meta
 */
function flow_inkorg_manual_own_post(array $m, array $manual): bool
{
    if ($manual['to'] === '') {
        return false;
    }
    require_once __DIR__ . '/../ses_outbound.php'; // svarsrutan kan köra hit före första sändningen
    $source = (string) ($m['source'] ?? '');
    $from = mb_strtolower(trim((string) ($m['from'] ?? '')));

    return $source === 'manual-case' || str_starts_with($source, 'outbound-')
        || ($manual['from'] !== '' && $from === $manual['from'])
        || ($from !== '' && isset(flow_ses_outbound_tenant_sender_map()[$from]));
}

/** Tenantens egna adresser (SES-avsändare och bolagens brevlådor) är aldrig mottagare i ett Nytt ärende: mejlet skulle läsas in igen som «kund». */
function flow_inkorg_manual_own_recipient(string $to): bool
{
    require_once __DIR__ . '/../ses_outbound.php';
    $to = mb_strtolower(trim($to));

    return isset(flow_ses_outbound_tenant_sender_map()[$to]) || flow_inkorg_mailbox_address($to);
}

/**
 * Fri adress som tillhör exakt en befintlig kontakt hos denna tenant (i användarens bolag, och kontaktens bolag är tomt eller ärendets):
 * kontaktens id, annars ''. Flera kontakter med samma adress är tvetydigt och kopplas inte.
 */
function flow_inkorg_case_contact_for_address(string $to, string $company): string
{
    $ids = [];
    foreach (flow_inkorg_recipient_search($to, 20) as $hit) {
        if (in_array($to, $hit['emails'], true) && ($hit['company'] === '' || $hit['company'] === $company)) {
            $ids[$hit['contact_id']] = true;
        }
    }

    return count($ids) === 1 ? (string) array_key_first($ids) : '';
}

/**
 * Skapa ett ärende med mottagare (och eventuell kontakt). Skickar inget.
 *
 * @param array<string, mixed> $in company (bolag eller ses:<adress>), to, contact_id (valfri), subject, send_key (hex 8–64)
 * @return array{thread_id: string, company: string, to: string, contact_id: string, created: bool}
 */
function flow_inkorg_case_create(array $in, string $author): array
{
    // Ingen inloggning ger inga compose-bolag (flow_inkorg_compose_companies), så resolve_from nekar.
    $from = flow_inkorg_compose_resolve_from((string) ($in['company'] ?? ''));
    $company = $from['company'];
    $sesFrom = $from['ses_from'];
    $to = mb_strtolower(trim((string) ($in['to'] ?? '')));
    $subject = trim((string) ($in['subject'] ?? ''));
    if (filter_var($to, FILTER_VALIDATE_EMAIL) === false
        || (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($to))
        || flow_inkorg_reply_blocked($to)
        || flow_inkorg_manual_own_recipient($to)) {
        if (function_exists('flow_lead_source_blocked') && flow_lead_source_blocked($to) && function_exists('flow_lead_block_log')) {
            flow_lead_block_log('manual-case', flow_lead_source_id($to));
        }
        throw new InvalidArgumentException('Ogiltig mottagare.');
    }
    if ($subject === '') {
        throw new InvalidArgumentException('Skriv ett ämne.');
    }
    $subject = mb_substr(preg_replace('/[\r\n]+/', ' ', $subject) ?? '', 0, 300);
    $sendKey = strtolower(trim((string) ($in['send_key'] ?? '')));
    if (preg_match('/^[a-f0-9]{8,64}$/', $sendKey) !== 1) {
        $sendKey = bin2hex(random_bytes(8));
    }
    // Klientens contact_id litas aldrig på: kontakten måste finnas hos denna tenant, höra till användarens bolag (eller sakna bolag)
    // och mottagaren måste vara en av kontaktens egna adresser.
    $contactId = trim((string) ($in['contact_id'] ?? ''));
    if ($contactId === '') {
        $contactId = flow_inkorg_case_contact_for_address($to, $company); // fri adress som hör till en kontakt: koppla den
    }
    $customerName = '';
    if ($contactId !== '') {
        $contact = flow_kontakt_fetch($contactId); // aktuell tenants lager: en annan kunds contact_id finns inte här
        if (!is_array($contact) || !flow_inkorg_contact_in_scope($contact)) {
            throw new InvalidArgumentException('Kontakten finns inte.');
        }
        if (!in_array($to, flow_inkorg_contact_emails($contact), true)) {
            throw new InvalidArgumentException('Mottagaren hör inte till kontakten.');
        }
        $customerName = mb_substr(trim((string) (flow_contacts_sole_view_from_contact($contact)['name'] ?? '')), 0, 120);
    }
    $sender = $sesFrom !== '' ? $sesFrom : flow_inkorg_sender($company);
    if ($sender === '' || filter_var($sender, FILTER_VALIDATE_EMAIL) === false) {
        $sender = 'ingen-adress@' . flow_outbound_message_host();
    }
    $threadKey = 'm-' . substr(hash('sha256', flow_tenant_param() . '|' . $sendKey), 0, 16);
    // Samma send_key två gånger: samma ärende, inget nytt meddelande (trådnyckeln bär tenanten).
    if (is_array(flow_inkorg_thread_one($threadKey))) {
        return ['thread_id' => $threadKey, 'company' => $company, 'to' => $to, 'contact_id' => $contactId, 'created' => false];
    }
    $mid = 'new-' . substr(hash('sha256', flow_tenant_param() . '|' . $sendKey), 0, 24) . '@' . flow_outbound_message_host();
    // Inte source=outbound-*: det räknas som utskick i inkorg_auto. Typen gör att ärendet syns i «Att göra».
    $ing = flow_inkorg_ingest([
        'message_id' => $mid,
        'from' => $sender,
        'from_name' => (string) flow_company_name($company),
        'to' => $to,
        'subject' => $subject,
        'received_at' => date('c'),
        'body_text' => '',
        'source' => 'manual-case',
        'company' => $company,
        'thread_key' => $threadKey,
        'preset_labels' => [
            'type' => 'Kräver åtgärd från oss',
            'action' => flow_inkorg_derived_action('Kräver åtgärd från oss'),
            'priority' => flow_inkorg_default_priority('Kräver åtgärd från oss'),
            'confidence' => 100,
            'source' => 'manual',
            'reason' => 'Nytt ärende skapat av ' . mb_substr($author, 0, 80),
            'add_tags' => [],
            'needs_review' => false,
        ],
    ]);
    if (empty($ing['ok'])) {
        throw new RuntimeException('Kunde inte skapa ärendet.');
    }
    $tid = (string) ($ing['thread_id'] ?? $threadKey);
    $created = empty($ing['duplicate']);
    if ($created) {
        flow_inkorg_thread_write($tid, static function (array $t) use ($company, $contactId, $to, $customerName, $sesFrom, $author): array {
            $t['company'] = $company;
            $t['status'] = 'open';
            if ($contactId !== '') {
                $t['contact_id'] = $contactId;
            }
            $t['customer_email'] = $to;
            $t['customer_name'] = $customerName;
            $t['customer_source'] = 'manual';
            $t['manual_to'] = $to;
            $t['manual_from'] = $sesFrom;
            $t['manual_first'] = 1;
            $t['created_by'] = mb_substr($author, 0, 80);
            $t['updated_at'] = date('c');

            return $t;
        });
    }

    return ['thread_id' => $tid, 'company' => $company, 'to' => $to, 'contact_id' => $contactId, 'created' => $created];
}

/**
 * conversationId för det mejl som nyss skickades från ärendet (Graph sendMail ger inget svar med id). Läser bara Skickat:
 * senaste mejlet med samma ämne till samma mottagare. Tom sträng om det inte hittas; kundens svar blir då ett eget ärende.
 */
function flow_inkorg_sent_conversation(string $mailbox, string $subject, string $to, string $sentAfter = ''): string
{
    if ($mailbox === '' || !function_exists('flow_graph_api')) {
        return '';
    }
    $q = 'users/' . rawurlencode($mailbox) . '/mailFolders/sentitems/messages?$top=10&$orderby=sentDateTime%20desc&$select=id,subject,conversationId,toRecipients,sentDateTime';
    for ($i = 0; $i < 2; $i++) {
        if ($i > 0) {
            usleep(1200000); // Skickat kan släpa några sekunder
        }
        $list = flow_graph_api('GET', $q);
        foreach ((array) ($list['body']['value'] ?? []) as $m) {
            if (!is_array($m) || trim((string) ($m['subject'] ?? '')) !== trim($subject) || (string) ($m['conversationId'] ?? '') === '') {
                continue;
            }
            // Äldre mejl med samma ämne och mottagare (tidigare ärende) är aldrig det nyss skickade.
            $sentAt = (string) ($m['sentDateTime'] ?? '');
            if ($sentAfter !== '' && ($sentAt === '' || strtotime($sentAt) < strtotime($sentAfter))) {
                continue;
            }
            foreach ((array) ($m['toRecipients'] ?? []) as $r) {
                if (strcasecmp((string) ($r['emailAddress']['address'] ?? ''), $to) === 0) {
                    return (string) $m['conversationId'];
                }
            }
        }
    }

    return '';
}

/** Som flow_inkorg_sent_conversation, men ett Graph-fel efter lyckad sändning stoppar inget (kundens svar blir då ett eget ärende). */
function flow_inkorg_sent_conversation_safe(string $mailbox, string $subject, string $to, string $sentAfter = ''): string
{
    try {
        return flow_inkorg_sent_conversation($mailbox, $subject, $to, $sentAfter);
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('inkorg.nytt-arende-konversation', $e);
        }

        return '';
    }
}

/**
 * SES ger inget conversationId: kundens svar trådas på Message-ID. Det första mejlet från ärendet sparas därför som utgående post
 * i tråden, så In-Reply-To/References i svaret träffar ärendet (samma mönster som flow_outbound_record). Ett fel här stoppar aldrig ett skickat mejl.
 *
 * @param array<string, mixed> $res svaret från flow_ses_outbound_send
 */
function flow_inkorg_manual_record_sent(string $tid, string $company, array $res, string $to, string $subject, string $body): void
{
    $mid = trim((string) ($res['message_id'] ?? ''), '<> ');
    $from = trim((string) ($res['from'] ?? ''));
    if ($mid === '' || filter_var($from, FILTER_VALIDATE_EMAIL) === false) {
        return;
    }
    try {
        flow_inkorg_ingest([
            'message_id' => $mid,
            'from' => $from,
            'from_name' => (string) flow_company_name($company),
            'to' => $to,
            'subject' => $subject,
            'received_at' => date('c'),
            'body_text' => $body,
            'source' => 'outbound-' . $company,
            'company' => $company,
            'thread_key' => $tid,
            'preset_labels' => ['type' => 'Kräver åtgärd från oss', 'action' => flow_inkorg_derived_action('Kräver åtgärd från oss'),
                'priority' => flow_inkorg_default_priority('Kräver åtgärd från oss'), 'confidence' => 100, 'source' => 'manual',
                'reason' => 'Första mejlet i Nytt ärende', 'add_tags' => [], 'needs_review' => false],
        ]);
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('inkorg.nytt-arende-sparat', $e);
        }
    }
}

/**
 * Nytt ärende med text: intern anteckning (förval) eller utskick till kunden (bara kind=reply) i det nyss skapade ärendet.
 * Utskicket går den vanliga vägen flow_inkorg_send_in_thread (samma grindar och send_guard).
 * Texten sparas aldrig som svarsutkast: ett fel kan ha kommit efter lyckad transport och ett utkast kunde då skickas två gånger.
 * Vid fel kontrolleras dedupe-markeringen (skrivs efter lyckad transport); syns den är mejlet skickat, annars sparas texten som intern anteckning.
 * Idempotent: created=false (samma send_key igen) gör inget, så ingen dubbel anteckning eller sändning.
 *
 * @param array<string, mixed> $p POST (body, kind, send_key)
 * @return array{text: string, flash: string, notice: bool} text: note|sent|not_sent|unconfirmed|unsaved|exists|''; notice: beskedet måste visas för användaren
 */
function flow_inkorg_case_new_text(string $tid, array $p, string $author, bool $created): array
{
    $body = is_string($p['body'] ?? null) ? trim($p['body']) : ''; // body[]=x blir ingen text (och ingen «Array» till kund)
    $body = mb_substr($body, 0, 20000); // samma tak som add_draft och den skickade posten; maxlength i dialogen är bara webbläsarens
    if ($body === '') {
        return ['text' => '', 'flash' => '', 'notice' => false];
    }
    if (!$created) {
        // Samma send_key igen (dubbelklick, eller omförsök efter tappat svar). Anteckning och sändning är redan gjorda eller inte:
        // säg ärligt att texten inte lades till nu, så att användaren tittar i ärendet i stället för att skriva om den blint.
        return ['text' => 'exists', 'flash' => 'Ärendet fanns redan. Texten lades inte till igen. Öppna ärendet och kontrollera innan du skriver den på nytt.', 'notice' => true];
    }
    $saveNote = static function () use ($tid, $body, $author): bool {
        try {
            flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => $body], $author);

            return true;
        } catch (Throwable $e) {
            if (function_exists('flow_log_uncaught')) {
                flow_log_uncaught('inkorg.nytt-arende-anteckning', $e);
            }

            return false;
        }
    };
    $unsaved = ['text' => 'unsaved', 'flash' => 'Ärendet skapat, men texten kunde inte sparas. Skriv den i ärendet.', 'notice' => true];
    if (!is_string($p['kind'] ?? null) || $p['kind'] !== 'reply') { // allt utom exakt «reply» är anteckning: gamla klienter utan kind skickar aldrig
        return $saveNote() ? ['text' => 'note', 'flash' => 'Ärendet skapat. Anteckningen är sparad.', 'notice' => false] : $unsaved;
    }
    $sendKey = (string) ($p['send_key'] ?? '');
    try {
        $d = flow_inkorg_send_in_thread($tid, ['body' => $body, 'send_key' => $sendKey, 'status_after' => 'open'], $author);

        $from = trim((string) ($d['from'] ?? ''));
        $toAddr = trim((string) ($d['to'] ?? ''));

        return ['text' => 'sent', 'flash' => $from !== '' && $toAddr !== '' ? 'Skickat från ' . $from . ' till ' . $toAddr . '.' : 'Ärendet skapat och skickat.', 'notice' => false];
    } catch (Throwable $e) {
        if (function_exists('flow_log_uncaught')) {
            flow_log_uncaught('inkorg.nytt-arende-sandning', $e);
        }
        try { // fel efter lyckad transport: dedupe-markeringen finns, då är mejlet skickat
            $t = flow_inkorg_thread_one($tid);
            $to = is_array($t) ? flow_inkorg_manual_to($t + ['id' => $tid]) : '';
            $sent = $to !== '' && flow_inkorg_send_seen($tid, flow_inkorg_send_dedupe($tid, ['send_key' => $sendKey], $body, $to));
        } catch (Throwable) {
            $sent = false; // kontrollen själv föll: obekräftat
        }
        if ($sent) {
            return ['text' => 'sent', 'flash' => 'Ärendet skapat och skickat.', 'notice' => false];
        }
        // InvalidArgumentException kastas bara före transport (eller när transporten svarade nej, t.ex. demons mejltak): säkert inte skickat.
        $definitelyNot = $e instanceof InvalidArgumentException;
        $whyMsg = $definitelyNot ? rtrim(trim($e->getMessage()), '.') : '';
        $why = $whyMsg !== '' ? $whyMsg . '. ' : '';
        if (!$saveNote()) {
            return ['text' => 'unsaved', 'notice' => true, 'flash' => $definitelyNot
                ? 'Ärendet skapat, men meddelandet skickades inte: ' . $why . 'Texten sparades inte. Skriv den i ärendet.'
                : 'Ärendet skapat. Texten sparades inte och det går inte att bekräfta om meddelandet skickades. Kontrollera ärendet innan du skickar igen.'];
        }
        if ($definitelyNot) {
            return ['text' => 'not_sent', 'notice' => true, 'flash' => 'Ärendet skapat, men meddelandet skickades inte: ' . $why . 'Texten är sparad som intern anteckning.'];
        }

        return ['text' => 'unconfirmed', 'flash' => 'Ärendet skapat, men det gick inte att bekräfta att meddelandet skickades. Texten är sparad som intern anteckning. Kontrollera ärendet innan du skickar till kunden.', 'notice' => true];
    }
}
