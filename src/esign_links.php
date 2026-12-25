<?php

declare(strict_types=1);

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/fullmakt/FullmaktRepository.php';
require_once __DIR__ . '/esign/LinkRepository.php';

/**
 * E-signeringens koppling till Kontakter och Affärer, och vem ett dokument väntar på. Bara kunder (tenant 2 och uppåt):
 * Flow ser och skriver inget av det här. Id:n från klienten slås alltid upp hos kunden innan de sparas.
 * Inget här skickar något, och varken signerade PDF:er eller bevisloggen rörs.
 */

/** Så många dagar innan väntan markeras. Samma gräns som Att göra (DASHBOARD_ATTGORA_ESIGN_WAIT_DAYS). */
const FLOW_ESIGN_WAIT_LONG_DAYS = 3;

function flow_esign_links_on(): bool
{
    return function_exists('flow_tenant_is_known_customer') && flow_tenant_is_known_customer()
        && !(function_exists('flow_restricted_is_limited') && flow_restricted_is_limited());
}

/** Kontakternas och affärernas kod. E-signering är en lätt sida, så filerna laddas först när en koppling ska läsas. */
function flow_esign_links_boot(): void
{
    foreach (flow_bootstrap_reminders_files() as $file) {
        require_once __DIR__ . '/' . $file;
    }
    require_once __DIR__ . '/deals/domain.php';
    require_once __DIR__ . '/fullmakt_signed.php';
    require_once __DIR__ . '/esign.php';
    require_once __DIR__ . '/esign_store.php';
    flow_esign_boot_store();
}

function flow_esign_links_repo(): ?FlowEsignLinkRepository
{
    if (!flow_esign_links_on()) {
        return null;
    }
    require_once __DIR__ . '/datastore.php'; // flow_data_pdo(): Kontakter-sidan laddar den inte
    $pdo = flow_data_pdo();

    return $pdo instanceof PDO ? flow_esign_link_repo($pdo) : null;
}

/** Kontakten hos aktuell kund och tillåtet bolag, annars null. @return array{id:string,name:string,email:string,phone:string}|null */
function flow_esign_contact(string $contactId): ?array
{
    $contactId = trim($contactId);
    if ($contactId === '' || !flow_esign_links_on()) {
        return null;
    }
    flow_esign_links_boot();
    $pdo = flow_deal_pdo();
    $row = $pdo instanceof PDO ? flow_deal_contact_row($pdo, $contactId) : null;
    if ($row === null) {
        return null;
    }
    $view = flow_contacts_sole_view_from_contact($row);

    return ['id' => $contactId, 'name' => trim((string) ($view['name'] ?? '')), 'email' => flow_kontakt_row_email($row), 'phone' => flow_kontakt_row_phone($row)];
}

/** Affären hos aktuell kund, annars null. @return array<string, mixed>|null */
function flow_esign_deal(int $dealId): ?array
{
    if ($dealId < 1 || !flow_esign_links_on()) {
        return null;
    }
    flow_esign_links_boot();
    $pdo = flow_deal_pdo();
    if (!$pdo instanceof PDO || !flow_deals_enabled()) {
        return null;
    }
    try {
        return flow_deal_load($pdo, $dealId);
    } catch (InvalidArgumentException) {
        return null;
    }
}

/**
 * Kontaktsöket på sidan: träffarna har bara id, namn och plats. E-post och telefon lämnas ut först för den valda kontakten (cid).
 *
 * @return array<string, mixed>
 */
function flow_esign_contact_answer(string $q, string $contactId): array
{
    if (!flow_esign_links_on()) {
        return ['ok' => false, 'hits' => []];
    }
    if ($contactId !== '') {
        $contact = flow_esign_contact($contactId);

        return ['ok' => $contact !== null, 'contact' => $contact];
    }
    flow_esign_links_boot();

    return ['ok' => true, 'hits' => flow_deal_contact_search($q, 8)];
}

/**
 * Förifyllning av nytt dokument från en affär (affar) eller en kontakt (kontakt). Okända id ger null.
 *
 * @param array<string, mixed> $in
 * @return array{deal:?array<string,mixed>,contact:?array{id:string,name:string,email:string,phone:string}}
 */
function flow_esign_prefill(array $in): array
{
    $text = static fn (string $key): string => is_scalar($in[$key] ?? null) ? trim((string) $in[$key]) : '';
    $deal = flow_esign_deal((int) $text('affar'));
    $contactId = $text('kontakt');

    return ['deal' => $deal, 'contact' => flow_esign_contact($contactId !== '' ? $contactId : (string) ($deal['contact_id'] ?? ''))];
}

/**
 * Kopplar ett nytt utkast till formulärets kontakt och affär. Med $fill (start från mall) fylls en signatär med kontaktens
 * uppgifter: den första utan e-post, annars den första som signerar. En kontakt utan e-post tar aldrig över en signatär som
 * redan har en adress. Skickar inget.
 *
 * @param array<string, mixed> $doc
 * @param array<string, mixed> $post
 */
function flow_esign_links_apply(array $doc, array $post, bool $fill = false): void
{
    $repo = flow_esign_links_repo();
    $token = (string) ($doc['token'] ?? '');
    if ($repo === null || $token === '') {
        return;
    }
    $post['kontakt'] = is_scalar($post['kontakt'] ?? null) ? trim((string) $post['kontakt']) : '';
    $deal = flow_esign_deal(is_scalar($post['affar'] ?? null) ? (int) $post['affar'] : 0);
    $contact = flow_esign_contact($post['kontakt']);
    if ($deal === null && $contact === null) {
        return;
    }
    try {
        if ($deal !== null) {
            $repo->setDeal($token, (int) $deal['id']);
        }
        $signers = array_values(array_filter(flow_esign_signers($token), static fn (array $s): bool => (string) ($s['role'] ?? 'signer') !== 'viewer'));
        if ($contact === null || $signers === []) {
            return;
        }
        $pick = $signers[0];
        if ($fill) {
            foreach ($signers as $s) {
                if (trim((string) ($s['email'] ?? '')) === '') {
                    $pick = $s;
                    break;
                }
            }
            if ($contact['email'] === '' && trim((string) ($pick['email'] ?? '')) !== '') {
                return;
            }
            flow_esign_signer_update((int) $pick['id'], ['name' => flow_esign_clip($contact['name'], 160), 'email' => flow_esign_clip($contact['email'], 160)]);
            // Dokumentets mottagare är alltid första raden: Redigera (flow_esign_apply_edit) skriver tillbaka dit.
            $first = flow_esign_signers($token)[0];
            $doc = array_merge($doc, ['namn' => $first['name'], 'invite_namn' => $first['name'], 'epost' => $first['email'], 'invite_epost' => $first['email']]);
            fullmakt_save_pending($doc);
        }
        if ($contact['phone'] !== '') {
            flow_esign_signer_update((int) $pick['id'], ['phone' => flow_esign_clip($contact['phone'], 40)]);
        }
        $repo->replaceContacts($token, [(int) $pick['id'] => $contact['id']]);
    } catch (PDOException $e) {
        error_log('esign_links: ' . substr($e->getMessage(), 0, 200)); // dokumentet är sparat; bara kopplingen saknas
    }
}

/** Signatärernas kontakter. @return array<int, string> signatär-id => kontakt-id */
function flow_esign_signer_contacts(string $docToken): array
{
    $out = [];
    foreach (flow_esign_links_repo()?->forDoc($docToken) ?? [] as $link) {
        if ($link['signer_id'] > 0 && $link['contact_id'] !== '') {
            $out[$link['signer_id']] = $link['contact_id'];
        }
    }

    return $out;
}

/** Sparar signatärernas kontakter. Id som inte finns hos kunden släpps. @param array<int, string> $contacts signatär-id => kontakt-id */
function flow_esign_signer_contacts_save(string $docToken, array $contacts): void
{
    $repo = flow_esign_links_repo();
    if ($repo === null) {
        return;
    }
    $contacts = array_filter($contacts, static fn (string $id, int $signer): bool => $signer > 0 && flow_esign_contact($id) !== null, ARRAY_FILTER_USE_BOTH);
    if ($contacts === [] && flow_esign_signer_contacts($docToken) === []) {
        return;
    }
    try {
        $repo->replaceContacts($docToken, $contacts);
    } catch (PDOException $e) {
        error_log('esign_links: ' . substr($e->getMessage(), 0, 200));
    }
}

/**
 * Släpper kontakten för signatärer vars e-post har ändrats: ny adress kan vara en annan person. Var den tom är det en komplettering.
 *
 * @param list<array<string, mixed>> $before signatärsraderna före ändringen
 */
function flow_esign_signer_contacts_release(string $docToken, array $before): void
{
    $links = $kept = flow_esign_signer_contacts($docToken);
    if ($links === []) {
        return;
    }
    $now = array_column(flow_esign_signers($docToken), 'email', 'id');
    foreach ($before as $row) {
        $old = trim((string) ($row['email'] ?? ''));
        if ($old !== '' && strcasecmp($old, trim((string) ($now[$row['id']] ?? ''))) !== 0) {
            unset($kept[(int) $row['id']]);
        }
    }
    if ($kept !== $links) {
        flow_esign_signer_contacts_save($docToken, $kept);
    }
}

/** Kopian av ett utkast får samma kontakter och affär. @param array<int, int> $newIdOf gammalt signatär-id => nytt */
function flow_esign_links_copy(string $fromToken, string $toToken, array $newIdOf): void
{
    $contacts = [];
    foreach (flow_esign_signer_contacts($fromToken) as $signer => $contactId) {
        $contacts[$newIdOf[$signer] ?? 0] = $contactId;
    }
    flow_esign_signer_contacts_save($toToken, $contacts);
    $deal = flow_esign_doc_deal($fromToken);
    if ($deal !== null) {
        flow_esign_links_apply(['token' => $toToken], ['affar' => $deal['id']]);
    }
}

/** Dokumentets affär. @return array<string, mixed>|null */
function flow_esign_doc_deal(string $docToken): ?array
{
    foreach (flow_esign_links_repo()?->forDoc($docToken) ?? [] as $link) {
        if ($link['signer_id'] === 0) {
            return flow_esign_deal($link['deal_id']);
        }
    }

    return null;
}

/**
 * Dokument ur token-listan, utan borttagna och testdokument.
 *
 * @param list<string> $tokens
 * @return array<string, array<string, mixed>>
 */
function flow_esign_docs_by_tokens(array $tokens): array
{
    $pdo = $tokens !== [] && function_exists('flow_data_pdo') ? flow_data_pdo() : null;
    if (!$pdo instanceof PDO) {
        return [];
    }
    $out = [];
    try {
        foreach (FullmaktRepository::on($pdo)->rowsByTokens($tokens) as $row) {
            $doc = json_decode((string) $row['payload'], true);
            if (!is_array($doc)) {
                continue;
            }
            $doc = ['token' => (string) $row['token'], 'status' => strtolower((string) $row['status'])] + $doc + ['created_at' => (string) $row['created_at']];
            if (!flow_esign_is_deleted($doc) && !flow_esign_doc_is_test($doc)) {
                $out[$doc['token']] = $doc;
            }
        }
    } catch (PDOException) {
        return [];
    }

    return $out;
}

/**
 * Raderna som kontaktkortet och affären visar. Tom href när E-signering är avstängd: raden visas utan länk.
 *
 * @param array<string, array<string, mixed>> $docs
 * @return list<array{id:string,title:string,lage:string,status:string,date:string,wait:string,href:string}>
 */
function flow_esign_link_rows(array $docs): array
{
    if ($docs === []) {
        return []; // e-signeringens kod laddas först när det finns dokument
    }
    flow_esign_signers_warm(array_keys($docs));
    flow_esign_invite_queue_warm($docs);
    $on = flow_app_module_on('fullmakter');
    $out = [];
    foreach ($docs as $doc) {
        $id = flow_esign_public_id($doc);
        $lage = flow_esign_list_status($doc);
        $at = '';
        foreach (['signed_at', 'sent_at', 'created_at'] as $key) {
            if ($at === '') {
                $at = trim((string) ($doc[$key] ?? ''));
            }
        }
        $out[] = [
            'id' => $id, 'title' => flow_esign_card_title($doc), 'lage' => $lage, 'status' => flow_esign_list_label($lage), 'date' => $at,
            'wait' => flow_esign_wait_text($doc), 'href' => $on ? flow_url('index.php?' . http_build_query(['p' => 'fullmakter', 'kort' => $id])) : '',
        ];
    }

    return $out;
}

/** @return list<array{id:string,title:string,lage:string,status:string,date:string,wait:string,href:string}> */
function flow_esign_deal_docs(int $dealId): array
{
    $repo = flow_esign_links_repo();
    if ($repo === null || $dealId < 1) {
        return [];
    }
    $tokens = $repo->tokensForDeal($dealId);
    if ($tokens === []) {
        return [];
    }
    flow_esign_links_boot();

    return flow_esign_link_rows(flow_esign_docs_by_tokens($tokens));
}

/**
 * Kontakternas dokument, två frågor oavsett antal kontakter.
 *
 * @param list<string> $contactIds
 * @return array<string, array<string, array<string, mixed>>> kontakt-id => token => dokument
 */
function flow_esign_contact_docs(array $contactIds): array
{
    $byContact = flow_esign_links_repo()?->tokensForContacts($contactIds) ?? [];
    if ($byContact === []) {
        return [];
    }
    flow_esign_links_boot();
    $docs = flow_esign_docs_by_tokens(array_values(array_unique(array_merge(...array_values($byContact)))));

    return array_map(static fn (array $tokens): array => array_intersect_key($docs, array_flip($tokens)), $byContact);
}

/** Läser signatärerna för dokumenten som ska visas, i ett svep. @param list<string> $tokens */
function flow_esign_signers_warm(array $tokens): void
{
    $repo = flow_esign_links_repo();
    if ($repo !== null) {
        $tokens = array_values(array_filter(array_map('strval', $tokens), static fn (string $t): bool => $t !== ''));
        $GLOBALS['_FLOW_ESIGN_SIGNERS'] = $repo->signersByDoc($tokens) + array_fill_keys($tokens, []);
    }
}

/**
 * Vem dokumentet väntar på och i hur många kalenderdagar. Null när inget väntar eller när det köade utskicket misslyckades
 * (brickan säger «Ej skickat»). Räknas från den tidigaste inbjudan som inte är besvarad, även en köad, och «Skicka igen» nollställer inte. Äldre dokument utan signatärsrader räknas från utskicket.
 *
 * @param array<string, mixed> $doc
 * @return array{days:int,names:list<string>}|null
 */
function flow_esign_waiting(array $doc): ?array
{
    if (!in_array(flow_esign_list_status($doc), ['skickat', 'oppet', 'delvis'], true)
        || flow_esign_invite_queue_state($doc) === 'failed') {
        return null;
    }
    $names = [];
    $since = null;
    $signers = $GLOBALS['_FLOW_ESIGN_SIGNERS'][(string) ($doc['token'] ?? '')] ?? [];
    foreach ($signers as $s) {
        if (!FlowEsignLinkRepository::isWaiting($s)) {
            continue;
        }
        $names[] = trim((string) $s['name']) !== '' ? trim((string) $s['name']) : trim((string) $s['email']);
        $at = flow_esign_doc_time($s, ['invited_at', 'sent_at']);
        $since = $since === null ? $at : min($since, $at ?? $since);
    }
    if ($names === [] && $signers !== [] && !empty($doc['esign_v2'])) {
        return null; // ingen inbjuden är kvar, till exempel när nästa signatär aldrig fick sin inbjudan
    }
    $since ??= flow_esign_doc_time($doc, ['sent_at', 'created_at']);
    if ($since === null) {
        return null;
    }
    $zone = new DateTimeZone('Europe/Stockholm');
    $day = static fn (DateTimeImmutable $d): DateTimeImmutable => $d->setTimezone($zone)->setTime(0, 0);
    $diff = $day(new DateTimeImmutable('@' . $since))->diff($day(flow_esign_clock()));

    return ['days' => $diff->invert === 1 ? 0 : (int) $diff->days, 'names' => $names !== [] ? $names : [flow_esign_card_name($doc)]];
}

/** «Väntar sedan 3 dagar», eller tomt. @param array<string, mixed> $doc */
function flow_esign_wait_text(array $doc): string
{
    $wait = flow_esign_waiting($doc);

    return match (true) {
        $wait === null => '',
        $wait['days'] === 0 => 'Väntar sedan i dag',
        $wait['days'] === 1 => 'Väntar sedan 1 dag',
        default => 'Väntar sedan ' . $wait['days'] . ' dagar',
    };
}

/** Dokument som väntar på den inloggades egen signatur. @return array<string, true> token => true */
function flow_esign_waiting_on_me(): array
{
    $email = flow_esign_links_on() ? (string) (flow_esign_actor_fields('me')['me_email'] ?? '') : '';
    $tokens = $email !== '' ? (flow_esign_links_repo()?->tokensWaitingOn($email) ?? []) : [];
    if ($tokens === []) {
        return [];
    }
    flow_esign_boot_store(); // utan status.php ser flow_esign_list_status inte att länken har gått ut

    return array_map(
        static fn (): bool => true,
        array_filter(flow_esign_docs_by_tokens($tokens), static fn (array $d): bool => in_array(flow_esign_list_status($d), ['skickat', 'oppet', 'delvis'], true))
    );
}
