<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, stängning och återöppning av ärenden där utskick skickats.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Produkt på en påminnelse, ur rubrik och etiketter. Tomt om den inte går att läsa.
 *
 * @param array<string,mixed> $rem
 */
function flow_inkorg_reminder_offer(array $rem): string
{
    $direct = trim((string) ($rem['product'] ?? ''));
    if ($direct !== '' && function_exists('flow_reminder_product_code')) {
        $code = flow_reminder_product_code($direct);
        if (in_array($code, ['laddbox', 'batteri', 'sol', 'sol+batteri'], true)) {
            return $code;
        }
    }
    $tags = $rem['tags'] ?? '';
    if (is_array($tags)) {
        $tags = implode(' ', array_map('strval', $tags));
    }
    $hay = mb_strtolower(trim((string) ($rem['title'] ?? '') . ' ' . (string) $tags));
    $flat = str_replace([' ', '_', '-'], '', $hay);
    if (str_contains($flat, 'sol+batteri') || preg_match('/sol(?:celler)?\s*(?:\+|och|plus)\s*batter/u', $hay) === 1) {
        return 'sol+batteri';
    }
    if (preg_match('/solcell/u', $hay) === 1) {
        return 'sol';
    }
    if (preg_match('/batter/u', $hay) === 1) {
        return 'batteri';
    }
    if (preg_match('/elbil|laddbox|laddare/u', $hay) === 1) {
        return 'laddbox';
    }
    return '';
}

/** Tar bort adresser om en orsak ändå skulle innehålla en. */
function flow_inkorg_close_quoted_text(string $reason): string
{
    $clean = trim((string) preg_replace('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/iu', '', $reason));
    return $clean !== '' ? $clean : 'ingen träff att stänga på';
}

function flow_inkorg_reminder_links_thread(array $rem, string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    $stored = trim((string) ($rem['thread_id'] ?? ''));
    if ($stored !== '' && $stored === $tid) {
        return true;
    }
    return flow_lead_reminder_has_thread((string) ($rem['note'] ?? ''), $tid);
}

/**
 * Påminnelse för samma kund och produkt, öppen eller klar.
 * Koppling: ärende-id, mail-länk eller kontakt.
 *
 * @param array<string,mixed> $thread
 * @return array{state:string,id:int}
 */
function flow_inkorg_close_quoted_reminder(array $thread, string $offer, string $email, string $contactId): array
{
    $tid = (string) ($thread['id'] ?? '');
    $email = mb_strtolower(trim($email));
    $contactId = trim($contactId);
    $linked = [];
    $rows = function_exists('flow_reminders_every') ? flow_reminders_every(flow_store()) : flow_list_reminders(flow_store(), true);
    foreach ($rows as $rem) {
        if (!is_array($rem) || (int) ($rem['id'] ?? 0) < 1) {
            continue;
        }
        if (function_exists('flow_reminder_is_trashed') && flow_reminder_is_trashed($rem)) {
            continue;
        }
        $remEmail = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        $remContact = trim((string) ($rem['contact_id'] ?? ''));
        $byThread = flow_inkorg_reminder_links_thread($rem, $tid);
        $byEmail = $email !== '' && $remEmail !== '' && $email === $remEmail;
        $byContact = $contactId !== '' && $remContact !== '' && $contactId === $remContact;
        if (!$byThread && !$byEmail && !$byContact) {
            continue;
        }
        $rem['_by_thread'] = $byThread;
        $linked[] = $rem;
    }
    $emails = [];
    foreach ($linked as $rem) {
        $one = mb_strtolower(trim((string) ($rem['email'] ?? '')));
        if ($one !== '') {
            $emails[$one] = true;
        }
    }
    if (count($emails) > 1) {
        return ['state' => 'multiple', 'id' => 0];
    }
    $match = 0;
    $wrong = false;
    foreach ($linked as $rem) {
        $got = flow_inkorg_reminder_offer($rem);
        $byThread = !empty($rem['_by_thread']);
        $remContact = trim((string) ($rem['contact_id'] ?? ''));
        $byContact = $contactId !== '' && $remContact !== '' && $remContact === $contactId;
        // sol och sol+batteri är samma offert (flow_offer_product_family). Titeln "Sol+batteri" ska stänga en sol-lead.
        $family = $got !== '' && $offer !== '' ? flow_offer_product_family($got) : '';
        $same = $got === $offer || ($family !== '' && $family === flow_offer_product_family($offer));
        if ($same || ($got === '' && ($byThread || $byContact) && $offer !== '')) {
            $match = (int) $rem['id'];
            continue;
        }
        if ($got !== '') {
            $wrong = true;
        }
    }
    if ($match > 0) {
        return ['state' => 'match', 'id' => $match];
    }
    if ($wrong) {
        return ['state' => 'wrong_product', 'id' => 0];
    }
    return ['state' => 'none', 'id' => 0];
}

/**
 * Offert via samma spärr som send_quote. Träff, ingen träff, eller oläsbar källa.
 *
 * @param array<string,mixed> $thread
 * @return array{state:string}
 */
function flow_inkorg_close_quoted_quote(array $thread, string $rcpt): array
{
    try {
        $sources = flow_auto_quote_sent_sources($thread, $rcpt, true, false);
    } catch (Throwable $e) {
        unset($e);
        return ['state' => 'error'];
    }
    $saw = false;
    foreach ($sources as $name => $row) {
        if (!is_array($row) || (string) ($row['why'] ?? '') === '') {
            continue;
        }
        if (function_exists('flow_inkorg_close_quote_source_address_only')
            && flow_inkorg_close_quote_source_address_only((string) $name, $row)) {
            continue;
        }
        $saw = true;
        if ((string) ($row['why'] ?? '') === 'timeout' || (string) ($row['status'] ?? '') === 'timeout') {
            return ['state' => 'timeout'];
        }
        return ['state' => !empty($row['hit']) ? 'hit' : 'error'];
    }
    if (!$saw && !filter_var($rcpt, FILTER_VALIDATE_EMAIL)) {
        return ['state' => 'error'];
    }
    return ['state' => 'miss'];
}

function flow_inkorg_manual_close_note(): string
{
    return 'stängd manuellt via hook';
}

function flow_inkorg_offer_label(string $offer): string
{
    return ['batteri' => 'Batteri', 'laddbox' => 'Elbilsladdare', 'sol' => 'Solceller med batteri'][$offer] ?? 'okänd produkt';
}

/** Produktord i offertämne, bilagenamn eller anteckningens parentes. */
function flow_inkorg_product_from_text(string $text): string
{
    $hay = mb_strtolower($text);
    if ($hay === '') {
        return '';
    }
    if (preg_match('/solcell/u', $hay) === 1) {
        return 'sol';
    }
    if (preg_match('/batter/u', $hay) === 1) {
        return 'batteri';
    }
    if (preg_match('/elbil|laddbox|laddare/u', $hay) === 1) {
        return 'laddbox';
    }
    return '';
}

function flow_inkorg_text_is_quote(string $text): bool
{
    if (flow_inkorg_product_from_text($text) !== '') {
        return true;
    }
    return preg_match('/offert|prisförslag|kalkyl/u', mb_strtolower($text)) === 1;
}

function flow_inkorg_seller_offer(string $email, string $company): string
{
    $email = mb_strtolower(trim($email));
    if ($email === '' || !function_exists('flow_gp_owner_email')) {
        return '';
    }
    foreach (['batteri', 'laddbox', 'sol'] as $offer) {
        $who = mb_strtolower(flow_gp_owner_email($offer, $company));
        if ($who !== '' && $who === $email) {
            return $offer;
        }
    }
    return '';
}

/**
 * Okänd produkt. Känd när ärendets egna utgående mejl (säljarens adress, offertens ämne/bilaga) pekar på en produkt.
 * Motstridigt blir osäkert och får inte stängas. Ingen Graph.
 *
 * @param array<string,mixed> $thread
 * @return array{state:string,offer:string,quote:string}
 */
function flow_inkorg_resolve_unknown_offer(array $thread, string $company, bool $quoteShaped = false): array
{
    $none = ['state' => 'none', 'offer' => '', 'quote' => 'miss'];
    $textOffers = [];
    $sellerOffers = [];
    $quote = false;
    $vagueQuote = false;
    foreach ((array) ($thread['drafts'] ?? []) as $d) {
        if (!is_array($d) || ($d['kind'] ?? '') !== 'note') {
            continue;
        }
        $body = (string) ($d['body'] ?? '');
        if (preg_match('/Offert \(([^)\n]+)\) skickad(?!es)/u', $body, $m) !== 1) {
            continue;
        }
        $quote = true;
        $product = flow_inkorg_product_from_text($m[1]);
        if ($product === '') {
            $vagueQuote = true;
        } else {
            $textOffers[$product] = true;
        }
    }
    foreach ((array) ($thread['messages'] ?? []) as $m) {
        if (!is_array($m)) {
            continue;
        }
        $from = mb_strtolower(trim((string) ($m['from'] ?? '')));
        $src = (string) ($m['source'] ?? '');
        $outgoing = str_starts_with($src, 'outbound') || (function_exists('flow_inkorg_own_address') && flow_inkorg_own_address($from));
        if (!$outgoing) {
            continue;
        }
        $names = [];
        foreach ((array) ($m['attachments'] ?? []) as $att) {
            if (!is_array($att)) {
                continue;
            }
            $names[] = trim((string) ($att['filename'] ?? $att['name'] ?? ''));
        }
        $blob = trim((string) ($m['subject'] ?? '') . ' ' . implode(' ', $names));
        $product = flow_inkorg_product_from_text($blob);
        $seller = flow_inkorg_seller_offer($from, $company);
        $shaped = flow_inkorg_text_is_quote($blob);
        if ($seller !== '' && (!$quoteShaped || $shaped)) {
            $sellerOffers[$seller] = true;
            $quote = true;
        }
        if ($product !== '') {
            $textOffers[$product] = true;
            $quote = true;
        } elseif ($shaped) {
            $quote = true;
            $vagueQuote = true;
        }
    }
    $decide = static function (array $offers, bool $sent, bool $vague) use ($none): array {
        $offers = array_keys($offers);
        if (count($offers) > 1) {
            return ['state' => 'uncertain', 'offer' => '', 'quote' => $sent ? 'hit' : 'miss'];
        }
        if (count($offers) === 1) {
            return ['state' => 'known', 'offer' => $offers[0], 'quote' => 'hit'];
        }
        if ($vague && $sent) {
            return ['state' => 'uncertain', 'offer' => '', 'quote' => 'hit'];
        }
        return $none;
    };
    $localOffers = $textOffers + $sellerOffers;
    if (count($textOffers) > 1 || (count($textOffers) === 1 && count($sellerOffers) === 1 && !isset($sellerOffers[array_key_first($textOffers)]))) {
        return ['state' => 'uncertain', 'offer' => '', 'quote' => 'hit'];
    }
    return $decide($localOffers, $quote, $vagueQuote);
}


/** Skriver produktetiketten på ärendet så påminnelse och stängning ser den. */
function flow_inkorg_stamp_offer(string $tid, string $offer): void
{
    $tag = ['batteri' => 'batteri', 'laddbox' => 'elbilsladdare', 'sol' => 'sol'][$offer] ?? '';
    $product = ['batteri' => 'batteri', 'laddbox' => 'elbilsladdare', 'sol' => 'solceller'][$offer] ?? '';
    if ($tag === '' || $tid === '') {
        return;
    }
    flow_inkorg_thread_write($tid, static function (array $t) use ($tag): array {
        $tags = array_values(array_unique(array_merge(array_map('strval', (array) ($t['tags'] ?? [])), [$tag])));
        $t['tags'] = $tags;
        return $t;
    });
    $thread = flow_auto_thread_by_id($tid);
    $mid = is_array($thread) ? (string) ($thread['first']['id'] ?? '') : '';
    if ($mid === '' || !function_exists('flow_inkorg_update')) {
        return;
    }
    flow_inkorg_update($mid, static function (array $m) use ($offer, $product): array {
        $labels = (array) ($m['labels'] ?? []);
        if (trim((string) ($labels['offer'] ?? '')) === '') {
            $labels['offer'] = $offer;
        }
        $current = trim((string) ($labels['product'] ?? ''));
        if ($current === '' || mb_strtolower($current) === 'okänd produkt') {
            $labels['product'] = $product;
        }
        $m['labels'] = $labels;
        return $m;
    });
}

function flow_inkorg_mark_hook_closed(string $tid, string $via): void
{
    flow_inkorg_thread_set($tid, 'closed', null);
    flow_inkorg_thread_write($tid, static function (array $t) use ($via): array {
        $t['hook_closed'] = $via;
        unset($t['hook_reopened_at']);
        return $t;
    });
}

/**
 * Ett ärende. $quoteState hit|miss|error hoppar över en ny spärr när den redan är gjord.
 * dry skriver inget. Annars stängs bara när både offert och påminnelse är säkra.
 *
 * @param array<string,mixed> $thread
 * @return array{category:string,thread_id:string,reason:string,status?:int}
 */
function flow_inkorg_close_quoted_row(array $thread, bool $dry, ?string $quoteState = null, string $via = 'close_quoted'): array
{
    $tid = (string) ($thread['id'] ?? '');
    $blank = static function (string $category, string $reason, int $status = 0) use ($tid): array {
        $row = [
            'category' => $category,
            'thread_id' => $tid,
            'reason' => flow_inkorg_close_quoted_text($reason),
        ];
        if ($status > 0) {
            $row['status'] = $status;
        }
        return $row;
    };
    if ($tid === '') {
        return $blank('skip', 'ärende saknas');
    }
    if (!empty($thread['deleted'])) {
        return $blank('skip', 'ärendet är borttaget');
    }
    $status = (string) ($thread['status'] ?? '');
    if (!in_array($status, ['open', 'waiting_customer', 'waiting_supplier'], true)) {
        return $blank('skip', $status === 'closed' ? 'redan stängd' : 'ärendet är inte öppet');
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if ($company !== 'hq' && $company !== 'branch') {
        return $blank('skip', 'bolaget går inte att läsa');
    }
    if ($company !== 'branch' && function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread)) {
        return $blank('skip', 'importerat ärende');
    }
    $msg = flow_auto_quote_lead_message($thread);
    if ($msg === []) {
        return $blank('skip', 'inget kundmejl');
    }
    $isLead = flow_lead_is_lead($thread, $msg);
    // Bara manuell stängning (inbox.close, via=close) går på Filial. Svep och automatik är spärrade som på main (Kim-trådar undantagna).
    $kimCase = $company === 'branch' && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid);
    if ($company === 'branch' && $via !== 'close' && !$kimCase) {
        return $blank('branch', 'filial är skrivskyddad', 403);
    }
    $offer = flow_lead_infer_offer($msg, (array) ($thread['tags'] ?? []));
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (trim((string) ($meta['reopened_at'] ?? '')) !== '') {
        return $blank('reopened', 'kunden har svarat');
    }
    if (trim((string) ($meta['hook_reopened_at'] ?? '')) !== '') {
        return $blank('reopened', 'öppnad via hook');
    }
    $labels = (array) ($msg['labels'] ?? []);
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $name = trim((string) ($cust['name'] ?? ''));
    if ($name === '') {
        $name = trim((string) ($msg['from_name'] ?? ''));
    }
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    if ($email === '') {
        $email = mb_strtolower(trim((string) ($msg['from'] ?? '')));
    }
    $junk = (string) ($labels['type'] ?? '') === 'Skräp'
        || (string) ($labels['intent'] ?? '') === 'skrap'
        || flow_inkorg_thread_is_test($thread)
        || ($email !== '' && flow_auto_test_email($email))
        || ($name !== '' && flow_auto_test_name($name));
    if ($junk) {
        return $blank('junk', 'ser ut som skräp');
    }
    if (!$isLead) {
        $resolved = flow_inkorg_resolve_unknown_offer($thread, $company, true);
        if (($resolved['quote'] ?? '') === 'timeout') {
            return $blank('timeout', 'timeout');
        }
        if ($resolved['state'] === 'uncertain') {
            return $blank('uncertain_product', 'okänd produkt');
        }
        if ($resolved['state'] !== 'known' || ($resolved['quote'] ?? '') !== 'hit') {
            if (($resolved['quote'] ?? '') === 'miss') {
                return $blank('skip', 'ingen offert i skickat');
            }
            return $blank('skip', 'produkten går inte att läsa');
        }
        $offer = (string) $resolved['offer'];
        $quoteState = 'hit';
        if (!$dry) {
            flow_inkorg_stamp_offer($tid, $offer);
            $fresh = flow_auto_thread_by_id($tid);
            if (is_array($fresh)) {
                $thread = $fresh;
            }
        }
    } elseif ($offer === '') {
        $resolved = flow_inkorg_resolve_unknown_offer($thread, $company);
        if (($resolved['quote'] ?? '') === 'timeout') {
            return $blank('timeout', 'timeout');
        }
        if ($resolved['state'] === 'uncertain') {
            return $blank('uncertain_product', 'okänd produkt');
        }
        if ($resolved['state'] !== 'known') {
            return $blank('skip', 'produkten går inte att läsa');
        }
        $offer = $resolved['offer'];
        if ($quoteState === null && $resolved['quote'] === 'hit') {
            $quoteState = 'hit';
        } elseif ($quoteState === null && $resolved['quote'] === 'error') {
            return $blank('source_error', 'källa oläsbar');
        }
        if (!$dry) {
            flow_inkorg_stamp_offer($tid, $offer);
            $fresh = flow_auto_thread_by_id($tid);
            if (is_array($fresh)) {
                $thread = $fresh;
            }
        }
    }
    if ($quoteState === null) {
        $quoteState = flow_inkorg_close_quoted_quote($thread, $email)['state'];
    }
    if ($quoteState === 'timeout') {
        return $blank('timeout', 'timeout');
    }
    if ($quoteState === 'error') {
        return $blank('source_error', 'källa oläsbar');
    }
    $reminder = flow_inkorg_close_quoted_reminder($thread, $offer, $email, (string) ($thread['contact_id'] ?? ''));
    if ($reminder['state'] === 'multiple') {
        return $blank('multiple_customers', 'flera kunder');
    }
    $hasQuote = $quoteState === 'hit';
    $hasReminder = $reminder['state'] === 'match';
    if ($hasQuote && $hasReminder) {
        if (!$dry) {
            try {
                if (!flow_inkorg_quote_sent_mark($thread)) {
                    $basis = function_exists('flow_inkorg_quote_close_basis')
                        ? flow_inkorg_quote_close_basis($thread, $offer)
                        : ['name' => 'graph_search', 'date' => '', 'product' => $offer];
                    $product = $basis['product'] !== '' ? $basis['product'] : $offer;
                    if ($product === '') {
                        return $blank('uncertain_product', 'okänd produkt');
                    }
                    flow_auto_quote_sent_remember($tid, $basis['name'], ['hit' => true, 'date' => $basis['date']], $product);
                }
                flow_inkorg_mark_hook_closed($tid, $via);
            } catch (FlowInkorgWriteException $e) {
                unset($e);
                return $blank('locked', 'skrivskyddad', 403);
            }
        }
        return $blank('closed', 'offert och påminnelse');
    }
    if ($reminder['state'] === 'wrong_product') {
        return $blank('product_mismatch', 'påminnelsen gäller annan produkt');
    }
    if ($hasQuote) {
        return $blank('quote_only', 'offert utan påminnelse');
    }
    if ($hasReminder) {
        return $blank('reminder_only', 'påminnelse utan offert');
    }
    return $blank('neither', 'varken offert eller påminnelse');
}

function flow_inkorg_close_retry_ensure(PDO $pdo): void
{
    if (function_exists('flow_pdo_tx_busy') && flow_pdo_tx_busy($pdo)) {
        return;
    }
    InboxRestRepository::createCloseRetry($pdo, function_exists('flow_driver') && flow_driver() === 'mysql');
}

function flow_inkorg_close_retry_pdo(): ?PDO
{
    try {
        if (!function_exists('flow_driver') || flow_driver() === 'json' || !function_exists('flow_store')) {
            return null;
        }
        $store = flow_store();
        if (!$store instanceof FlowPdoStore) {
            return null;
        }
        $pdo = $store->pdo();
        flow_inkorg_close_retry_ensure($pdo);
        return $pdo;
    } catch (Throwable) {
        return null;
    }
}

/** @return array<string, array{at: string, why: string}> */
function flow_inkorg_close_retry_read(): array
{
    $pdo = flow_inkorg_close_retry_pdo();
    if (!$pdo instanceof PDO) {
        return [];
    }
    $out = [];
    foreach (InboxRestRepository::closeRetryRows($pdo) as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (string) ($row['thread_id'] ?? '');
        if ($id === '') {
            continue;
        }
        $out[$id] = [
            'at' => (string) ($row['created_at'] ?? ''),
            'why' => (string) ($row['why'] ?? ''),
        ];
    }
    return $out;
}

function flow_inkorg_close_stopped(string $tid, string $message): void
{
    $why = function_exists('flow_log_mask_text') ? trim(flow_log_mask_text($message)) : trim($message);
    if ($why === '') {
        $why = 'okänt fel';
    }
    $why = mb_substr($why, 0, 240);
    if (function_exists('flow_log_app_error')) {
        flow_log_app_error('inkorg', 'Stängning av offertärende stoppades. ' . $why);
    }
    flow_inkorg_close_retry_remember($tid, $why);
}

function flow_inkorg_close_retry_remember(string $tid, string $why): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    $why = function_exists('flow_log_mask_text') ? trim(flow_log_mask_text($why)) : trim($why);
    if ($why === '') {
        $why = 'okänt fel';
    }
    $why = mb_substr($why, 0, 240);
    $tid = mb_substr($tid, 0, 191);
    $pdo = flow_inkorg_close_retry_pdo();
    if (!$pdo instanceof PDO) {
        return;
    }
    InboxRestRepository::closeRetryUpsert($pdo, flow_driver() === 'mysql', [$tid, $why, date('Y-m-d H:i:s')]);
    InboxRestRepository::closeRetryTrim($pdo, 500);
}

function flow_inkorg_close_retry_forget(string $tid): void
{
    $tid = mb_substr(trim($tid), 0, 191);
    $pdo = flow_inkorg_close_retry_pdo();
    if ($tid === '' || !$pdo instanceof PDO) {
        return;
    }
    InboxRestRepository::closeRetryDelete($pdo, $tid);
}

function flow_inkorg_close_quoted_try(string $tid, ?string $quoteState = null): void
{
    if (isset($GLOBALS['FLOW_CLOSE_QUOTED_WATCH']) && is_callable($GLOBALS['FLOW_CLOSE_QUOTED_WATCH'])) {
        ($GLOBALS['FLOW_CLOSE_QUOTED_WATCH'])();
    }
    try {
        flow_inkorg_maybe_close_quoted($tid, $quoteState);
        flow_inkorg_close_retry_forget($tid);
    } catch (Throwable $e) {
        flow_inkorg_close_stopped($tid, $e->getMessage());
    }
}

/**
 * Ett ärende för stängning efter köad offert. SQL-rad när lagret finns.
 * JSON läser mejlen som redan ligger i minnet och plockar den här tråden.
 *
 * @return array<string,mixed>|null
 */
function flow_inkorg_close_quoted_thread(string $tid): ?array
{
    $tid = trim($tid);
    if ($tid === '') {
        return null;
    }
    $store = function_exists('flow_inkorg_sql_store_live') ? flow_inkorg_sql_store_live() : null;
    if ($store instanceof FlowPdoInkorgStore && function_exists('flow_inkorg_sql_open_row')) {
        $row = flow_inkorg_sql_open_row($store, $tid);

        return is_array($row) ? $row : null;
    }
    $msgs = [];
    if (function_exists('flow_inkorg_messages')) {
        foreach (flow_inkorg_messages() as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            if ((string) ($msg['thread_id'] ?? $msg['id'] ?? '') === $tid) {
                $msgs[] = $msg;
            }
        }
    }
    $stored = function_exists('flow_inkorg_thread_stored') && flow_inkorg_thread_stored($tid);
    if ($msgs === [] && !$stored) {
        return null;
    }
    if (!function_exists('flow_inkorg_thread_row')) {
        return null;
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];

    return flow_inkorg_thread_row($tid, $msgs, is_array($meta) ? $meta : []);
}

/**
 * Offerten är redan skickad (kön). Samma regel som inbox.close_quoted, ett ärende.
 * Läser inte hela inkorgslistan. Fel köas i inbox_close_retry och kastas inte vidare.
 */
function flow_inkorg_close_quoted_sent(string $tid): void
{
    $tid = trim($tid);
    if ($tid === '') {
        return;
    }
    if (isset($GLOBALS['FLOW_CLOSE_QUOTED_WATCH']) && is_callable($GLOBALS['FLOW_CLOSE_QUOTED_WATCH'])) {
        ($GLOBALS['FLOW_CLOSE_QUOTED_WATCH'])();
    }
    try {
        if (isset($GLOBALS['_FLOW_CLOSE_FAIL_ONCE']) && is_string($GLOBALS['_FLOW_CLOSE_FAIL_ONCE']) && $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'] !== '') {
            $fail = $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'];
            $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'] = '';
            throw new RuntimeException($fail);
        }
        $thread = flow_inkorg_close_quoted_thread($tid);
        if (!is_array($thread)) {
            flow_inkorg_close_retry_forget($tid);

            return;
        }
        $queued = function_exists('flow_inkorg_quote_queue_product') ? flow_inkorg_quote_queue_product($tid) : '';
        $queueRow = $queued !== '' && function_exists('flow_inkorg_case_quote_queue_row')
            ? flow_inkorg_case_quote_queue_row($tid)
            : null;
        if ($queued === '' || !is_array($queueRow)) {
            return;
        }
        $sentAt = trim((string) ($queueRow['sent_at'] ?? ''));
        $stamp = function_exists('flow_auto_sent_stamp') ? flow_auto_sent_stamp($sentAt !== '' ? $sentAt : date('c')) : $sentAt;
        // Markören i minnet hoppar över quote_sent_remember, som annars läser alla trådar.
        if (!function_exists('flow_inkorg_quote_sent_mark') || !flow_inkorg_quote_sent_mark($thread)) {
            $thread['quote_sent'] = [
                'source' => 'mail_queue',
                'date' => $stamp !== '' ? $stamp : date('Y-m-d'),
                'at' => date('c'),
                'product' => $queued,
            ];
        }
        if (!isset($GLOBALS['_FLOW_THREAD_FOR_CLOSE']) || !is_array($GLOBALS['_FLOW_THREAD_FOR_CLOSE'])) {
            $GLOBALS['_FLOW_THREAD_FOR_CLOSE'] = [];
        }
        $GLOBALS['_FLOW_THREAD_FOR_CLOSE'][$tid] = $thread;
        $row = flow_inkorg_close_quoted_row($thread, false, 'hit');
        if (($row['category'] ?? '') === 'closed' && function_exists('flow_inkorg_thread_write')) {
            flow_inkorg_thread_write($tid, static function (array $t) use ($stamp, $queued): array {
                $prev = is_array($t['quote_sent'] ?? null) ? $t['quote_sent'] : [];
                $tier = function_exists('flow_inkorg_quote_mark_tier') ? flow_inkorg_quote_mark_tier($prev) : '';
                if ($tier === 'yes') {
                    return $t;
                }
                $t['quote_sent'] = [
                    'source' => 'mail_queue',
                    'date' => $stamp !== '' ? $stamp : date('Y-m-d'),
                    'at' => date('c'),
                    'product' => $queued,
                ];

                return $t;
            });
        }
        flow_inkorg_close_retry_forget($tid);
    } catch (Throwable $e) {
        flow_inkorg_close_stopped($tid, $e->getMessage());
    }
}

function flow_inkorg_close_retry_drain(int $limit = 20): int
{
    $n = 0;
    foreach (array_keys(flow_inkorg_close_retry_read()) as $id) {
        if ($n >= $limit) {
            break;
        }
        $n++;
        $tid = (string) $id;
        try {
            flow_inkorg_maybe_close_quoted($tid);
            flow_inkorg_close_retry_forget($tid);
        } catch (Throwable $e) {
            $why = function_exists('flow_log_mask_text') ? trim(flow_log_mask_text($e->getMessage())) : '';
            flow_inkorg_close_retry_remember($tid, $why !== '' ? $why : 'okänt fel');
        }
    }
    return $n;
}

/**
 * Stänger ett Huvudkontor-ärende som är öppet, väntar på kund eller ligger i Parkerat när regeln redan är sann.
 * Ett kundsvar som öppnat ärendet igen lämnas öppet.
 *
 * @return array{category:string,thread_id:string,reason:string,status?:int}
 */
function flow_inkorg_maybe_close_quoted(string $tid, ?string $quoteState = null): array
{
    $tid = trim($tid);
    if ($tid === '') {
        return ['category' => 'skip', 'thread_id' => '', 'reason' => ''];
    }
    if (isset($GLOBALS['_FLOW_CLOSE_FAIL_ONCE']) && is_string($GLOBALS['_FLOW_CLOSE_FAIL_ONCE']) && $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'] !== '') {
        $fail = $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'];
        $GLOBALS['_FLOW_CLOSE_FAIL_ONCE'] = '';
        throw new RuntimeException($fail);
    }
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null) {
        return ['category' => 'skip', 'thread_id' => $tid, 'reason' => ''];
    }
    return flow_inkorg_close_quoted_row($thread, false, $quoteState);
}

/**
 * inbox.close_quoted. inkorg.close_quoted är samma anrop. dry=1 är standard.
 * Öppna Huvudkontor-leads med produkt. Både offert och påminnelse krävs för att stänga.
 * Räknar per utfall och listar ärende och orsak. Ingen adress. Ingenting raderas.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_close_quoted(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $counts = [
        'closed' => 0,
        'quote_only' => 0,
        'reminder_only' => 0,
        'source_error' => 0,
        'multiple_customers' => 0,
        'junk' => 0,
        'branch' => 0,
        'reopened' => 0,
        'product_mismatch' => 0,
        'uncertain_product' => 0,
        'neither' => 0,
        'timeout' => 0,
    ];
    $threads = [];
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        $row = flow_inkorg_close_quoted_row($thread, $dry, null);
        $category = (string) ($row['category'] ?? 'skip');
        if ($category === 'skip' || !array_key_exists($category, $counts)) {
            continue;
        }
        $counts[$category]++;
        $item = [
            'thread_id' => (string) ($row['thread_id'] ?? ''),
            'reason' => flow_inkorg_close_quoted_text((string) ($row['reason'] ?? '')),
        ];
        if (isset($row['status'])) {
            $item['status'] = (int) $row['status'];
        }
        $threads[] = $item;
    }
    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'counts' => $counts,
        'threads' => $threads,
    ];
}

function flow_inkorg_flag_on(mixed $value): bool
{
    if ($value === true || $value === 1 || $value === 1.0 || $value === '1') {
        return true;
    }
    return is_string($value) && in_array(strtolower(trim($value)), ['true', 'yes', 'ja', 'on'], true);
}

/**
 * @param array<string,mixed> $thread
 * @return array{ok:bool,dry:int,thread_id:string,status:string|int,reason:string}
 */
function flow_inkorg_close_result(array $thread, bool $dry, array $row): array
{
    $tid = (string) ($thread['id'] ?? $row['thread_id'] ?? '');
    $out = [
        'ok' => ((int) ($row['status'] ?? 0)) !== 403,
        'dry' => $dry ? 1 : 0,
        'thread_id' => $tid,
        'reason' => flow_inkorg_close_quoted_text((string) ($row['reason'] ?? '')),
    ];
    if (isset($row['status'])) {
        $out['status'] = (int) $row['status'];
        $out['ok'] = false;
        return $out;
    }
    $status = (string) ($thread['status'] ?? 'open');
    if (!$dry && ($row['category'] ?? '') === 'closed') {
        $status = 'closed';
    }
    $out['status'] = $status;
    return $out;
}

/**
 * inbox.close. inbox.handled och inkorg.close är samma anrop.
 * Ett Huvudkontor-ärende. dry=1 är standard. force=1 stänger utan offert och påminnelse
 * och antecknar då «stängd manuellt via hook». Samma väg för alla bolag. Ingenting raderas.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_close_one(array $in): array
{
    return flow_inkorg_close_one_body($in);
}

function flow_inkorg_close_one_body(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $force = flow_inkorg_flag_on($in['force'] ?? null);
    $tid = trim((string) ($in['thread_id'] ?? ''));
    if ($tid === '') {
        return ['ok' => false, 'error' => 'thread_id saknas'];
    }
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        return ['ok' => false, 'error' => 'not_found', 'thread_id' => $tid];
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if ($company !== '' && !flow_inkorg_company_manual($company)) {
        return [
            'ok' => false,
            'dry' => $dry ? 1 : 0,
            'thread_id' => $tid,
            'status' => 403,
            'reason' => 'skrivskyddad',
        ];
    }
    if ((string) ($thread['status'] ?? '') === 'closed') {
        return ['ok' => true, 'dry' => $dry ? 1 : 0, 'thread_id' => $tid, 'status' => 'closed', 'reason' => 'redan stängd'];
    }
    $row = flow_inkorg_close_quoted_row($thread, $dry, null, 'close');
    if (($row['category'] ?? '') === 'closed' || !$force) {
        $fresh = flow_auto_thread_by_id($tid);
        return flow_inkorg_close_result(is_array($fresh) ? $fresh : $thread, $dry, $row);
    }
    if (!$dry) {
        try {
            flow_inkorg_mark_hook_closed($tid, 'close');
            flow_inkorg_add_draft($tid, ['kind' => 'note', 'body' => flow_inkorg_manual_close_note()], 'Hook', 'manual');
        } catch (FlowInkorgWriteException $e) {
            unset($e);
            return [
                'ok' => false,
                'dry' => 0,
                'thread_id' => $tid,
                'status' => 403,
                'reason' => 'skrivskyddad',
            ];
        }
    }
    return [
        'ok' => true,
        'dry' => $dry ? 1 : 0,
        'thread_id' => $tid,
        'status' => $dry ? 'open' : 'closed',
        'reason' => flow_inkorg_manual_close_note(),
    ];
}

/**
 * Personnamn eller id mot personlistan. Tomt betyder att tilldelningen lämnas.
 *
 * @return array{ok:bool,id:string,set:bool,error?:string}
 */
function flow_inkorg_reopen_person(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['ok' => true, 'id' => '', 'set' => false];
    }
    $staff = function_exists('flow_inkorg_staff') ? flow_inkorg_staff() : [];
    foreach ($staff as $id => $name) {
        if (strcasecmp((string) $id, $raw) === 0 || strcasecmp((string) $name, $raw) === 0) {
            return ['ok' => true, 'id' => (string) $id, 'set' => true];
        }
    }
    $resolved = function_exists('flow_resolve_person_name') ? flow_resolve_person_name($raw) : null;
    if (is_string($resolved) && $resolved !== '') {
        foreach ($staff as $id => $name) {
            if (strcasecmp((string) $name, $resolved) === 0) {
                return ['ok' => true, 'id' => (string) $id, 'set' => true];
            }
        }
    }
    return ['ok' => false, 'id' => '', 'set' => false, 'error' => 'okänd person'];
}

/**
 * Typ mot listan i inkorgen. service och servicekund är Support (vyn Service).
 *
 * @return array{ok:bool,type:string,set:bool,error?:string}
 */
function flow_inkorg_reopen_type(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['ok' => true, 'type' => '', 'set' => false];
    }
    $key = mb_strtolower($raw);
    if (in_array($key, ['service', 'servicekund'], true)) {
        return ['ok' => true, 'type' => 'Support', 'set' => true];
    }
    foreach (flow_inkorg_type_store_list() as $type) {
        if (mb_strtolower($type) === $key) {
            return ['ok' => true, 'type' => $type, 'set' => true];
        }
    }
    return ['ok' => false, 'type' => '', 'set' => false, 'error' => 'okänd typ'];
}

function flow_inkorg_reopen_live_id(string $hsi): string
{
    return 'svc-' . substr(hash('sha256', 'reopen:' . $hsi), 0, 16);
}

/**
 * hsi- ligger i flow_hs_import_index och flow_hs_import_conv, inte i inkorgen.
 *
 * @return array{company:string,email:string,name:string,refs:list<string>,contact_id:string,has_conv:bool,reopened_live:string,status:string}|null
 */
function flow_inkorg_reopen_hsi_pack(string $tid): ?array
{
    if (preg_match('/^hsi-[a-f0-9]{16}$/', $tid) !== 1 || !function_exists('flow_hs_import_index_row_by_id')) {
        return null;
    }
    $row = flow_hs_import_index_row_by_id($tid);
    $conv = function_exists('flow_hs_import_read_conv') ? flow_hs_import_read_conv($tid) : null;
    if ($row === [] && !is_array($conv)) {
        return null;
    }
    $hasConv = is_array($conv);
    $conv = $hasConv ? $conv : [];
    $meta = is_array($conv['meta'] ?? null) ? $conv['meta'] : [];
    $company = (string) ($conv['company'] ?? $row['company'] ?? '');
    if ($company === 'branch') {
        $company = 'branch';
    }
    $refs = [];
    foreach ((array) ($conv['messages'] ?? []) as $message) {
        if (!is_array($message)) {
            continue;
        }
        $id = trim((string) ($message['id'] ?? ''));
        if ($id !== '') {
            $refs[] = $id;
        }
    }
    if ($refs === []) {
        foreach ((array) ($row['message_ids'] ?? []) as $id) {
            $id = trim((string) $id);
            if ($id !== '') {
                $refs[] = $id;
            }
        }
    }
    $email = '';
    $name = '';
    $pick = static function (string $from, string $label) use (&$email, &$name): void {
        if ($email !== '' || !filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return;
        }
        $email = $from;
        $name = str_contains($label, '@') ? '' : trim($label);
    };
    foreach ((array) ($conv['messages'] ?? []) as $message) {
        if (!is_array($message) || !empty($message['internal_note']) || (string) ($message['hs_thread_type'] ?? '') === 'note') {
            continue;
        }
        $pick(trim((string) ($message['from'] ?? '')), trim((string) ($message['from_name'] ?? '')));
    }
    $pick(trim((string) ($row['from'] ?? '')), trim((string) ($row['from_name'] ?? '')));
    return [
        'company' => $company,
        'email' => $email,
        'name' => $name,
        'refs' => array_values(array_slice(array_unique($refs), 0, 50)),
        'contact_id' => trim((string) ($meta['contact_id'] ?? $conv['contact_id'] ?? $row['contact_id'] ?? '')),
        'has_conv' => $hasConv,
        'reopened_live' => trim((string) ($meta['reopened_live'] ?? $row['reopened_live'] ?? '')),
        'status' => (string) ($meta['status'] ?? $conv['status'] ?? $row['status'] ?? 'closed'),
    ];
}

function flow_inkorg_reopen_linked(string $hsi, string $hint = ''): string
{
    $hint = trim($hint);
    if ($hint !== '' && function_exists('flow_inkorg_thread_stored') && flow_inkorg_thread_stored($hint)) {
        return $hint;
    }
    $id = flow_inkorg_reopen_live_id($hsi);
    if (function_exists('flow_inkorg_thread_stored') && flow_inkorg_thread_stored($id)) {
        return $id;
    }
    if (!function_exists('flow_inkorg_threads_meta')) {
        return '';
    }
    foreach (flow_inkorg_threads_meta() as $tid => $row) {
        if (is_array($row) && (string) ($row['hsi_id'] ?? '') === $hsi) {
            return (string) $tid;
        }
    }
    return '';
}

function flow_inkorg_reopen_apply_type(string $tid, string $type): void
{
    $target = '';
    $fallback = '';
    foreach (flow_inkorg_messages() as $message) {
        if (!is_array($message) || (string) ($message['thread_id'] ?? $message['id'] ?? '') !== $tid) {
            continue;
        }
        $id = (string) ($message['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $fallback = $id;
        if (empty($message['internal_note']) && (string) ($message['hs_thread_type'] ?? '') !== 'note') {
            $target = $id;
        }
    }
    if ($target === '') {
        $target = $fallback;
    }
    if ($target === '') {
        throw new RuntimeException('typ_utan_meddelande');
    }
    $row = flow_inkorg_update($target, static function (array $message) use ($type): array {
        $labels = (array) ($message['labels'] ?? []);
        $labels['type'] = $type;
        $labels['action'] = flow_inkorg_derived_action($type);
        $labels['priority'] = flow_inkorg_default_priority($type);
        $labels['source'] = 'manual';
        $message['labels'] = $labels;
        $message['no_auto'] = true;
        return $message;
    });
    if (!is_array($row)) {
        throw new RuntimeException('typ_skrevs_inte');
    }
}

/**
 * @param array<string,mixed> $extra
 * @return array<string,mixed>
 */
function flow_inkorg_reopen_public(bool $ok, bool $dry, array $extra): array
{
    $out = ['ok' => $ok, 'dry' => $dry ? 1 : 0, 'would_send' => false];
    foreach (['error', 'thread_id', 'live_thread_id', 'action', 'status', 'would_status', 'assignee', 'type', 'message_refs', 'reason'] as $key) {
        if (array_key_exists($key, $extra)) {
            $out[$key] = $extra[$key];
        }
    }
    return $out;
}

function flow_inkorg_reopen_log(Throwable $e): void
{
    if (!function_exists('flow_log_app_error')) {
        return;
    }
    flow_log_app_error('inbox.reopen', $e::class . ': ' . $e->getMessage());
}

/**
 * @param array{company:string,email:string,name:string,refs:list<string>,contact_id:string,has_conv:bool,reopened_live:string,status:string} $pack
 * @return array<string,mixed>
 */
function flow_inkorg_reopen_archive(string $tid, array $pack, bool $dry, string $assigneeId, bool $setAssignee, string $type, bool $setType, bool $confirmed): array
{
    $company = (string) $pack['company'];
    if ($company !== '' && !flow_inkorg_company_manual($company)) {
        return flow_inkorg_reopen_public(false, $dry, [
            'thread_id' => $tid,
            'status' => 403,
            'reason' => 'skrivskyddad',
        ]);
    }
    if (!$setType) {
        $type = 'Support';
        $setType = true;
    }
    $live = flow_inkorg_reopen_linked($tid, (string) $pack['reopened_live']);
    $action = $live === '' ? 'create' : 'reopen';
    $liveId = $live !== '' ? $live : flow_inkorg_reopen_live_id($tid);
    $current = $live !== '' && function_exists('flow_inkorg_thread_meta')
        ? (string) (flow_inkorg_thread_meta($live)['status'] ?? 'open')
        : (string) $pack['status'];
    $plan = [
        'thread_id' => $tid,
        'live_thread_id' => $liveId,
        'action' => $action,
        'status' => $dry ? ($current === '' ? 'closed' : $current) : 'open',
        'would_status' => 'open',
        'assignee' => $assigneeId,
        'type' => $type,
        'message_refs' => count($pack['refs']),
        'reason' => $action === 'create' ? 'nytt serviceärende från historik' : 'öppnad via hook',
    ];
    if ($dry) {
        return flow_inkorg_reopen_public(true, true, $plan);
    }
    if (!$confirmed) {
        return flow_inkorg_reopen_public(false, false, [
            'thread_id' => $tid,
            'live_thread_id' => $liveId,
            'error' => 'dry=0 kräver confirm=CONFIRM',
        ]);
    }
    if (isset($GLOBALS['_FLOW_REOPEN_FAIL']) && $GLOBALS['_FLOW_REOPEN_FAIL'] instanceof Throwable) {
        throw $GLOBALS['_FLOW_REOPEN_FAIL'];
    }
    $refs = $pack['refs'];
    $email = (string) $pack['email'];
    $name = (string) $pack['name'];
    $contactId = (string) $pack['contact_id'];
    if ($live === '') {
        $messageId = substr(hash('sha256', 'reopen-msg:' . $tid), 0, 16);
        $message = [
            'id' => $messageId,
            'message_id' => 'reopen-' . $tid,
            'from' => $email,
            'from_name' => $name,
            'to' => '',
            'subject' => 'Service',
            'body' => 'Historiktråd kopplad. Meddelanden refererade: ' . count($refs) . '.',
            'received_at' => date('c'),
            'source' => 'reopen_hook',
            'thread_id' => $liveId,
            'company' => flow_company_pick($company),
            'no_auto' => true,
            'hsi_id' => $tid,
            'message_refs' => $refs,
            'labels' => [
                'type' => $type,
                'action' => flow_inkorg_derived_action($type),
                'priority' => flow_inkorg_default_priority($type),
                'confidence' => 100,
                'source' => 'manual',
                'reason' => 'återöppnad från historik',
                'needs_review' => false,
            ],
        ];
        flow_inkorg_locked('messages', static function (?array $data) use ($message): array {
            $data = $data ?? ['messages' => []];
            foreach ((array) ($data['messages'] ?? []) as $row) {
                if (is_array($row) && (string) ($row['id'] ?? '') === (string) $message['id']) {
                    return [$row, null];
                }
            }
            $data['messages'][] = $message;
            return [$message, $data];
        });
    }
    flow_inkorg_thread_write($liveId, static function (array $thread) use ($tid, $liveId, $assigneeId, $setAssignee, $type, $setType, $refs, $email, $name, $contactId): array {
        $thread['status'] = 'open';
        $thread['status_source'] = 'manual';
        $thread['created_at'] = (string) ($thread['created_at'] ?? date('c'));
        $thread['updated_at'] = date('c');
        $thread['hsi_id'] = $tid;
        $thread['message_refs'] = $refs;
        $thread['no_auto'] = true;
        $thread['hook_reopened_at'] = date('c');
        unset($thread['hook_closed']);
        if ($setAssignee) {
            $thread['assignee'] = $assigneeId;
        }
        if ($contactId !== '' && trim((string) ($thread['contact_id'] ?? '')) === '') {
            $thread['contact_id'] = $contactId;
        }
        $linked = function_exists('flow_contacts_inbox_hold') && flow_contacts_inbox_hold()
            && trim((string) ($thread['contact_id'] ?? '')) !== '';
        if (!$linked && $email !== '' && trim((string) ($thread['customer_email'] ?? '')) === '') {
            $thread['customer_email'] = $email;
            $thread['customer_source'] = 'hsi';
        }
        if (!$linked && $name !== '' && trim((string) ($thread['customer_name'] ?? '')) === '') {
            $thread['customer_name'] = $name;
        }
        if ($setType) {
            flow_inkorg_reopen_apply_type($liveId, $type);
        }
        return $thread;
    });
    if ($pack['has_conv'] && function_exists('flow_hs_import_thread_write')) {
        flow_hs_import_thread_write($tid, static function (array $meta) use ($liveId): array {
            $meta['reopened_live'] = $liveId;
            return $meta;
        });
    }
    $plan['status'] = 'open';
    return flow_inkorg_reopen_public(true, false, $plan);
}

/**
 * inbox.reopen. Öppnar ett ärende som inbox.close eller inbox.close_quoted stängt.
 * assignee och type sätts i samma skrivning. hsi- finns bara i arkivet och blir
 * ett nytt öppet serviceärende. dry=1 är standard. dry=0 kräver confirm=CONFIRM.
 * Filial blir 403. Inget skickas.
 *
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_reopen_one(array $in): array
{
    try {
        return flow_inkorg_reopen_run($in);
    } catch (Throwable $e) {
        $sqlDown = $e->getMessage() === 'SQL saknas';
        if (!$sqlDown) {
            flow_inkorg_reopen_log($e);
        }
        return flow_inkorg_reopen_public(false, !flow_auto_send_quote_is_dry($in) ? false : true, [
            'thread_id' => trim((string) ($in['thread_id'] ?? '')),
            'error' => $sqlDown ? 'SQL saknas' : 'reopen_failed',
            'reason' => $sqlDown ? 'SQL saknas' : $e::class,
        ]);
    }
}

/**
 * @param array<string,mixed> $in
 * @return array<string,mixed>
 */
function flow_inkorg_reopen_run(array $in): array
{
    $dry = flow_auto_send_quote_is_dry($in);
    $confirmed = (string) ($in['confirm'] ?? '') === 'CONFIRM';
    $tid = trim((string) ($in['thread_id'] ?? ''));
    if ($tid === '') {
        return flow_inkorg_reopen_public(false, $dry, ['error' => 'thread_id saknas']);
    }
    $person = flow_inkorg_reopen_person((string) ($in['assignee'] ?? ''));
    if (!$person['ok']) {
        return flow_inkorg_reopen_public(false, $dry, ['thread_id' => $tid, 'error' => (string) ($person['error'] ?? 'okänd person')]);
    }
    $typed = flow_inkorg_reopen_type((string) ($in['type'] ?? ''));
    if (!$typed['ok']) {
        return flow_inkorg_reopen_public(false, $dry, ['thread_id' => $tid, 'error' => (string) ($typed['error'] ?? 'okänd typ')]);
    }
    $assigneeId = (string) $person['id'];
    $setAssignee = !empty($person['set']);
    $type = (string) $typed['type'];
    $setType = !empty($typed['set']);
    $thread = flow_auto_thread_by_id($tid);
    if ($thread === null || !empty($thread['deleted'])) {
        $pack = flow_inkorg_reopen_hsi_pack($tid);
        if ($pack === null) {
            return flow_inkorg_reopen_public(false, $dry, ['error' => 'not_found', 'thread_id' => $tid]);
        }
        return flow_inkorg_reopen_archive($tid, $pack, $dry, $assigneeId, $setAssignee, $type, $setType, $confirmed);
    }
    $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : '';
    if ($company !== '' && !flow_inkorg_company_manual($company)) {
        return flow_inkorg_reopen_public(false, $dry, [
            'thread_id' => $tid,
            'status' => 403,
            'reason' => 'skrivskyddad',
        ]);
    }
    $currentType = (string) ($thread['labels']['type'] ?? '');
    $currentAssignee = (string) ($thread['assignee'] ?? '');
    if ((string) ($thread['status'] ?? '') !== 'closed') {
        return flow_inkorg_reopen_public(true, $dry, [
            'thread_id' => $tid,
            'status' => (string) ($thread['status'] ?? 'open'),
            'assignee' => $setAssignee ? $assigneeId : $currentAssignee,
            'type' => $setType ? $type : $currentType,
            'reason' => 'inte stängd',
        ]);
    }
    $meta = function_exists('flow_inkorg_thread_meta') ? flow_inkorg_thread_meta($tid) : [];
    if (trim((string) ($meta['hook_closed'] ?? '')) === '') {
        return flow_inkorg_reopen_public(false, $dry, [
            'thread_id' => $tid,
            'status' => 'closed',
            'reason' => 'inte stängd via hook',
        ]);
    }
    $plan = [
        'thread_id' => $tid,
        'action' => 'reopen',
        'status' => $dry ? 'closed' : 'open',
        'would_status' => 'open',
        'assignee' => $setAssignee ? $assigneeId : $currentAssignee,
        'type' => $setType ? $type : $currentType,
        'reason' => 'öppnad via hook',
    ];
    if ($dry) {
        return flow_inkorg_reopen_public(true, true, $plan);
    }
    if (!$confirmed) {
        return flow_inkorg_reopen_public(false, false, [
            'thread_id' => $tid,
            'error' => 'dry=0 kräver confirm=CONFIRM',
        ]);
    }
    if (isset($GLOBALS['_FLOW_REOPEN_FAIL']) && $GLOBALS['_FLOW_REOPEN_FAIL'] instanceof Throwable) {
        throw $GLOBALS['_FLOW_REOPEN_FAIL'];
    }
    try {
        flow_inkorg_history_locked($tid);
    } catch (FlowInkorgWriteException $e) {
        unset($e);
        return flow_inkorg_reopen_public(false, false, [
            'thread_id' => $tid,
            'status' => 403,
            'reason' => 'skrivskyddad',
        ]);
    }
    flow_inkorg_thread_write($tid, static function (array $row) use ($tid, $assigneeId, $setAssignee, $type, $setType): array {
        $row['status'] = 'open';
        $row['status_source'] = 'manual';
        unset($row['hook_closed']);
        $row['hook_reopened_at'] = date('c');
        $row['updated_at'] = date('c');
        if ($setAssignee) {
            $row['assignee'] = $assigneeId;
        }
        if ($setType) {
            flow_inkorg_reopen_apply_type($tid, $type);
        }
        return $row;
    });
    return flow_inkorg_reopen_public(true, false, $plan);
}
