<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, kedjan kring utskick per påminnelse och diagnos av automatiska utskick.
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Samma påminnelse som inbox.leads: ärendets tråd eller mail-länk, annars samma kund inom 30 dagar.
 *
 * @param array<string, mixed> $thread
 */
function flow_quote_chain_leads_reminder_id(array $thread): int
{
    $tid = (string) ($thread['id'] ?? '');
    if ($tid !== '' && function_exists('flow_lead_find_reminder')) {
        $rem = flow_lead_find_reminder($tid, '');
        $id = is_array($rem) ? (int) ($rem['id'] ?? 0) : 0;
        if ($id > 0) {
            return $id;
        }
    }
    $msg = [];
    if (is_array($thread['first'] ?? null)) {
        $msg = $thread['first'];
    } elseif (isset($thread['messages'][0]) && is_array($thread['messages'][0])) {
        $msg = $thread['messages'][0];
    }
    $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    if (function_exists('flow_lead_recent_customer_reminder')) {
        $dup = flow_lead_recent_customer_reminder((string) ($cust['email'] ?? ''), (string) ($cust['phone'] ?? ''), $tid);
        $id = is_array($dup) ? (int) ($dup['id'] ?? 0) : 0;
        if ($id > 0) {
            return $id;
        }
    }
    $stored = (int) ($thread['reminder_id'] ?? 0);
    if ($stored < 1 && $tid !== '' && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        $stored = is_array($meta) ? (int) ($meta['reminder_id'] ?? 0) : 0;
    }

    return $stored > 0 ? $stored : 0;
}

/** @param array<string, mixed> $thread */
function flow_quote_chain_reminder_row(array $thread): ?array
{
    $id = flow_quote_chain_leads_reminder_id($thread);
    if ($id < 1 || !function_exists('flow_get_reminder') || !function_exists('flow_store')) {
        return null;
    }
    $row = flow_get_reminder(flow_store(), $id);

    return is_array($row) ? $row : null;
}

/** @return list<string> */
function flow_quote_chain_threads_for_reminder(int $rid): array
{
    if ($rid < 1) {
        return [];
    }
    $ids = [];
    $rem = function_exists('flow_get_reminder') && function_exists('flow_store') ? flow_get_reminder(flow_store(), $rid) : null;
    if (is_array($rem)) {
        $primary = trim((string) ($rem['thread_id'] ?? ''));
        if ($primary !== '') {
            $ids[] = $primary;
        }
    }
    foreach (flow_inkorg_threads() as $t) {
        if (!is_array($t)) {
            continue;
        }
        $id = (string) ($t['id'] ?? '');
        if ($id === '') {
            continue;
        }
        $stored = (int) ($t['reminder_id'] ?? 0);
        if ($stored < 1 && function_exists('flow_inkorg_thread_meta')) {
            $meta = flow_inkorg_thread_meta($id);
            $stored = is_array($meta) ? (int) ($meta['reminder_id'] ?? 0) : 0;
        }
        $linked = $stored === $rid || (is_array($rem) && function_exists('flow_inkorg_reminder_links_thread') && flow_inkorg_reminder_links_thread($rem, $id));
        if ($linked) {
            $ids[] = $id;
        }
    }

    return array_values(array_unique($ids));
}

function flow_quote_chain_offer_logged(string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    if (function_exists('flow_inbox_sent_load')) {
        foreach (flow_inbox_sent_load() as $row) {
            if (!is_array($row) || (string) ($row['thread_id'] ?? '') !== $tid) {
                continue;
            }
            $kind = mb_strtolower(trim((string) ($row['kind'] ?? '')));
            if (!in_array($kind, ['offert', 'offer', 'quote'], true)) {
                continue;
            }
            $outcome = mb_strtolower(trim((string) ($row['outcome'] ?? '')));
            if ($outcome === '' || $outcome === 'sent') {
                return true;
            }
        }
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    if (is_array($thread) && function_exists('flow_lead_quote_messages') && flow_lead_quote_messages($thread) !== []) {
        return true;
    }

    return false;
}

/** $verifierad: en osäker offertmarkering (flow_inkorg_quote_mark_tier uncertain) räknas inte, bara verifierad historik. Knappens spärr använder det. */
function flow_quote_chain_thread_quoted(string $tid, string $offer = '', bool $verifierad = false): bool
{
    if ($tid === '') {
        return false;
    }
    $thread = function_exists('flow_auto_thread_by_id') ? flow_auto_thread_by_id($tid) : null;
    $wantFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($offer) : '';
    $want = $wantFamily !== '' ? $wantFamily : (function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer));
    $classified = is_array($thread) && function_exists('flow_auto_thread_classified_offer')
        ? flow_auto_thread_classified_offer($thread)
        : '';
    $classFamily = function_exists('flow_offer_product_family') ? flow_offer_product_family($classified) : '';
    if ($classFamily !== '') {
        $classified = $classFamily;
    }
    if ($want === '' && $classified !== '') {
        $want = $classified;
    }
    $mark = is_array($thread) && is_array($thread['quote_sent'] ?? null) ? $thread['quote_sent'] : [];
    if ($mark === [] && function_exists('flow_inkorg_thread_meta')) {
        $meta = flow_inkorg_thread_meta($tid);
        $mark = is_array($meta) && is_array($meta['quote_sent'] ?? null) ? $meta['quote_sent'] : [];
    }
    $osaker = $verifierad && function_exists('flow_inkorg_quote_mark_tier') && flow_inkorg_quote_mark_tier($mark) === 'uncertain';
    if (!$osaker && function_exists('flow_quote_mark_matches_offer') && flow_quote_mark_matches_offer($mark, $want, $classified)) {
        return true;
    }
    if (!flow_quote_chain_offer_logged($tid)) {
        return false;
    }
    if ($want === '') {
        return true;
    }
    $products = !empty($mark['cached']) || !function_exists('flow_quote_mark_product_set')
        ? []
        : flow_quote_mark_product_set($mark);
    if ($products === []) {
        return $classified === '' || $classified === $want;
    }

    return isset($products[$want]);
}

/** @param array<string, mixed> $rem */
function flow_quote_chain_reminder_has_offer(array $rem, string $offer = ''): bool
{
    $rid = (int) ($rem['id'] ?? 0);
    $want = function_exists('flow_auto_quote_offer_key') ? flow_auto_quote_offer_key($offer) : trim($offer);
    if ($want === '' && function_exists('flow_inkorg_reminder_offer')) {
        $want = flow_inkorg_reminder_offer($rem);
    }
    foreach (flow_quote_chain_threads_for_reminder($rid) as $tid) {
        if (flow_quote_chain_thread_quoted($tid, $want)) {
            return true;
        }
    }
    $primary = trim((string) ($rem['thread_id'] ?? ''));

    return $primary !== '' && flow_quote_chain_thread_quoted($primary, $want);
}

function flow_quote_chain_inflight(string $tid): bool
{
    if ($tid === '') {
        return false;
    }
    if (!empty($GLOBALS['_FLOW_QUOTE_CHAIN_INFLIGHT'][$tid])) {
        return true;
    }
    if (function_exists('flow_inkorg_resend_inflight') && flow_inkorg_resend_inflight($tid) !== '') {
        return true;
    }
    if (!function_exists('flow_inbox_sent_load')) {
        return false;
    }
    foreach (flow_inbox_sent_load() as $row) {
        if (!is_array($row) || (string) ($row['thread_id'] ?? '') !== $tid) {
            continue;
        }
        $kind = mb_strtolower(trim((string) ($row['kind'] ?? '')));
        if (!in_array($kind, ['offert', 'offer', 'quote'], true)) {
            continue;
        }
        $outcome = mb_strtolower(trim((string) ($row['outcome'] ?? '')));
        if ($outcome === 'queued' && function_exists('flow_offer_force_stale_log') && flow_offer_force_stale_log($tid)) {
            continue;
        }
        if ($outcome === 'queued' || $outcome === 'running') {
            return true;
        }
    }

    return false;
}

/**
 * Produkt som ett riktigt utskick använder. Ett enskilt product-fält vinner.
 * Annars vinner påminnelsens produkt, så sol+batteri inte faller tillbaka till sol.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $labels
 */
function flow_quote_chain_resolved_offer(array $thread, array $labels): string
{
    $raw = (string) ($labels['offer'] ?? '');
    $offer = flow_auto_offer_canonical($raw) === 'sol+batteri' ? 'sol+batteri' : $raw;
    $exclusive = flow_lead_grok_product_exclusive($labels);
    if ($exclusive !== '') {
        return $exclusive;
    }
    $product = mb_strtolower(trim((string) ($labels['product'] ?? '')));
    if ($product === 'sol+batteri' || flow_auto_offer_canonical($product) === 'sol+batteri') {
        return 'sol+batteri';
    }
    $rem = flow_quote_chain_reminder_row($thread);
    if (is_array($rem)) {
        $remOffer = flow_inkorg_reminder_offer($rem);
        if (flow_auto_offer_is($remOffer)) {
            return $remOffer;
        }
    }

    return $offer;
}

/**
 * Brevlåda och mall-id som flow_auto_quote skulle använda för den här tråden.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array{offer:string,seller:string,template:string}
 */
function flow_quote_chain_send_identity(array $thread, array $msg): array
{
    $labels = (array) ($msg['labels'] ?? []);
    $offer = flow_quote_chain_resolved_offer($thread, $labels);
    $company = function_exists('flow_inkorg_thread_company') ? (string) flow_inkorg_thread_company($thread) : flow_company_fallback();
    $resendOffice = (string) ($GLOBALS['_FLOW_RESEND_OFFICE'] ?? '');
    if (in_array($resendOffice, flow_company_scan_ids(), true)) {
        $company = $resendOffice;
    }
    $templateOffer = $offer !== '' ? flow_auto_offer_mail($offer) : '';
    $set = function_exists('flow_auto_settings') ? flow_auto_settings() : [];
    $key = $templateOffer . '_' . $company;
    $variant = '';
    $split = false;
    if ($key === 'sol_hq') {
        $raw = trim((string) (($set['templates'][$key] ?? '')));
        $plainCustom = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-' . $offer . '-' . $company) : '';
        $solA = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-kopt') : '';
        $solB = function_exists('flow_notiser_active_body') ? flow_notiser_active_body('offert-sol-hq-eget') : '';
        $useSolMall = (function_exists('flow_auto_sol_hq_uses_sent_mall') && flow_auto_sol_hq_uses_sent_mall($raw))
            || $solA !== '' || $solB !== '';
        if ($useSolMall && $plainCustom === '') {
            $variant = flow_auto_sol_variant($msg);
            $split = true;
        }
    }
    $tid = (string) ($thread['id'] ?? '');
    $kimThread = $company === 'branch' && (!empty($GLOBALS['_FLOW_RESEND_KIM']) || (function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid)));
    if ($kimThread) {
        $GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE'] = true;
    }
    $seller = ($templateOffer !== '' && function_exists('flow_gp_owner_email')) ? flow_gp_owner_email($templateOffer, $company) : '';
    unset($GLOBALS['_FLOW_BRANCH_HS_KIM_QUOTE']);
    if ($kimThread && $seller === '' && in_array($offer, ['batteri', 'laddbox'], true)) {
        $seller = function_exists('flow_branch_hs_sender') ? (string) flow_branch_hs_sender() : flow_company_sender_email('branch');
    }
    if ($seller === '' && $templateOffer !== '' && function_exists('flow_quote_sender_email')) {
        $seller = flow_quote_sender_email($templateOffer, $company, '');
    }
    $template = '';
    if ($templateOffer !== '') {
        $template = function_exists('flow_notiser_quote_notice_id')
            ? flow_notiser_quote_notice_id($templateOffer, $company, $variant, $split)
            : 'offert-' . $templateOffer . '-' . $company;
    }

    return ['offer' => $offer, 'seller' => $seller, 'template' => $template];
}

/** @param array<string, mixed> $thread */
function flow_quote_chain_thread_message(array $thread): array
{
    if (function_exists('flow_auto_quote_lead_message')) {
        $msg = flow_auto_quote_lead_message($thread);
        if ($msg !== []) {
            return $msg;
        }
    }

    return is_array($thread['first'] ?? null) ? $thread['first'] : [];
}

function flow_quote_chain_thread_is_lead(string $tid): bool
{
    if ($tid === '' || !function_exists('flow_auto_thread_by_id') || !function_exists('flow_lead_is_lead')) {
        return false;
    }
    $thread = flow_auto_thread_by_id($tid);
    if (!is_array($thread)) {
        return false;
    }

    return flow_lead_is_lead($thread, flow_quote_chain_thread_message($thread));
}

/** En offert per påminnelse. Lead vinner. Annars påminnelsens tråd, annars lägsta id. */
function flow_quote_chain_target_thread(int $rid): string
{
    $ids = flow_quote_chain_threads_for_reminder($rid);
    if ($ids === []) {
        return '';
    }
    $rem = function_exists('flow_get_reminder') && function_exists('flow_store') ? flow_get_reminder(flow_store(), $rid) : null;
    $primary = is_array($rem) ? trim((string) ($rem['thread_id'] ?? '')) : '';
    $leads = [];
    foreach ($ids as $id) {
        if (flow_quote_chain_thread_is_lead($id)) {
            $leads[] = $id;
        }
    }
    $pool = $leads !== [] ? $leads : $ids;
    if ($primary !== '' && in_array($primary, $pool, true)) {
        return $primary;
    }
    sort($pool, SORT_STRING);

    return (string) $pool[0];
}

/**
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 * @return array{duplicate_why:string,sent_log_id:int,duplicate_thread:string}
 */
function flow_quote_chain_duplicate_why(array $thread, array $msg): array
{
    $tid = (string) ($thread['id'] ?? '');
    $rid = flow_quote_chain_leads_reminder_id($thread);
    $candidates = [];
    if ($rid > 0) {
        foreach (flow_quote_chain_threads_for_reminder($rid) as $oid) {
            if ($oid !== $tid) {
                $candidates[$oid] = true;
            }
        }
    }
    $target = $rid > 0 ? flow_quote_chain_target_thread($rid) : '';
    if ($target !== '' && $target !== $tid) {
        $candidates[$target] = true;
    }
    $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    if (function_exists('flow_lead_recent_customer_reminder')) {
        $recent = flow_lead_recent_customer_reminder((string) ($cust['email'] ?? ''), (string) ($cust['phone'] ?? ''), $tid);
        $recentId = is_array($recent) ? (int) ($recent['id'] ?? 0) : 0;
        if ($recentId > 0) {
            foreach (flow_quote_chain_threads_for_reminder($recentId) as $oid) {
                if ($oid !== $tid) {
                    $candidates[$oid] = true;
                }
            }
        }
    }
    $sentId = 0;
    $sentTid = '';
    if (function_exists('flow_inbox_sent_load')) {
        foreach (flow_inbox_sent_load() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $rowTid = (string) ($row['thread_id'] ?? '');
            if ($rowTid === '' || $rowTid === $tid || !isset($candidates[$rowTid])) {
                continue;
            }
            $kind = mb_strtolower(trim((string) ($row['kind'] ?? '')));
            if (!in_array($kind, ['offert', 'offer', 'quote'], true)) {
                continue;
            }
            $outcome = mb_strtolower(trim((string) ($row['outcome'] ?? '')));
            if (!in_array($outcome, ['', 'sent', 'queued', 'running'], true)) {
                continue;
            }
            $sentId = (int) ($row['id'] ?? 0);
            $sentTid = $rowTid;
            break;
        }
    }
    if ($sentTid === '' && $target !== '' && $target !== $tid) {
        $sentTid = $target;
    }
    $bits = [];
    if ($sentId > 0) {
        $bits[] = 'sent_log ' . $sentId;
    }
    if ($sentTid !== '') {
        $bits[] = 'thread ' . $sentTid;
    }

    return [
        'duplicate_why' => implode(' ', $bits),
        'sent_log_id' => $sentId,
        'duplicate_thread' => $sentTid,
    ];
}

/**
 * Annat ärende på samma påminnelse är samma offertmål, eller samma kund har offert eller kö.
 *
 * @param array<string, mixed> $thread
 * @param array<string, mixed> $msg
 */
function flow_quote_chain_duplicate_block(array $thread, array $msg): bool
{
    $tid = (string) ($thread['id'] ?? '');
    $rid = flow_quote_chain_leads_reminder_id($thread);
    if ($rid > 0) {
        $batch = $GLOBALS['_FLOW_QUOTE_CHAIN_BATCH'][$rid] ?? '';
        if (is_string($batch) && $batch !== '' && $batch !== $tid) {
            return true;
        }
        $target = flow_quote_chain_target_thread($rid);
        if ($target !== '' && $target !== $tid) {
            return true;
        }
    }
    $others = [];
    if ($rid > 0) {
        foreach (flow_quote_chain_threads_for_reminder($rid) as $oid) {
            if ($oid !== $tid) {
                $others[$oid] = true;
            }
        }
    }
    $cust = $msg !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = mb_strtolower(trim((string) ($cust['email'] ?? '')));
    $phone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($cust['phone'] ?? '')) : '';
    if (($email !== '' || $phone !== '') && function_exists('flow_lead_recent_customer_reminder')) {
        $recent = flow_lead_recent_customer_reminder($email, $phone, $tid);
        $recentId = is_array($recent) ? (int) ($recent['id'] ?? 0) : 0;
        if ($recentId > 0) {
            foreach (flow_quote_chain_threads_for_reminder($recentId) as $oid) {
                if ($oid !== $tid) {
                    $others[$oid] = true;
                }
            }
        }
    }
    $cut = time() - (flow_lead_duplicate_days() * 86400);
    foreach (flow_inkorg_threads() as $other) {
        if (!is_array($other)) {
            continue;
        }
        $oid = (string) ($other['id'] ?? '');
        if ($oid === '' || $oid === $tid || !empty($other['deleted'])) {
            continue;
        }
        $first = is_array($other['first'] ?? null) ? $other['first'] : [];
        $at = strtotime((string) ($first['received_at'] ?? $first['date'] ?? '')) ?: 0;
        if ($at > 0 && $at < $cut) {
            continue;
        }
        $old = $first !== [] && function_exists('flow_lead_customer') ? flow_lead_customer($first) : [];
        $oldEmail = mb_strtolower(trim((string) ($old['email'] ?? '')));
        $oldPhone = function_exists('flow_inkorg_party_phone') ? flow_inkorg_party_phone((string) ($old['phone'] ?? '')) : '';
        $same = ($email !== '' && $oldEmail !== '' && $email === $oldEmail)
            || ($phone !== '' && $oldPhone !== '' && $phone === $oldPhone);
        if ($same) {
            $others[$oid] = true;
        }
    }
    $want = function_exists('flow_auto_thread_classified_offer') ? flow_auto_thread_classified_offer($thread) : '';
    foreach (array_keys($others) as $oid) {
        if (flow_quote_chain_thread_quoted((string) $oid, $want) || flow_quote_chain_inflight((string) $oid)) {
            return true;
        }
    }

    return false;
}

/** @param array<string, mixed> $thread */
function flow_quote_chain_batch_claim(array $thread): void
{
    $rid = flow_quote_chain_leads_reminder_id($thread);
    $tid = (string) ($thread['id'] ?? '');
    if ($rid > 0 && $tid !== '') {
        $GLOBALS['_FLOW_QUOTE_CHAIN_BATCH'][$rid] = $tid;
    }
}

/**
 * inbox.autooffer_diag. Bara läsning. Visar varför en offert inte gick ut.
 * Skickar inget och tar inte igen öppna lead.
 *
 * @param array<string, mixed> $thread
 * @return array<string, mixed>
 */
function flow_autooffer_diag_row(array $thread): array
{
    $tid = (string) ($thread['id'] ?? '');
    $msg = is_array($thread['first'] ?? null) ? $thread['first'] : [];
    if ($msg === []) {
        foreach ((array) ($thread['messages'] ?? []) as $one) {
            if (is_array($one)) {
                $msg = $one;
                break;
            }
        }
    }
    $labels = (array) ($msg['labels'] ?? []);
    $stored = ($tid !== '' && function_exists('flow_inkorg_thread_meta')) ? flow_inkorg_thread_meta($tid) : $thread;
    if (!is_array($stored)) {
        $stored = $thread;
    }
    $quote = is_array($stored['quote_sent'] ?? null) ? $stored['quote_sent'] : [];
    $productOffer = flow_lead_grok_product_exclusive($labels);
    $rawOffer = (string) ($labels['offer'] ?? '');
    $identity = flow_quote_chain_send_identity($thread, $msg);
    $offer = $rawOffer;
    $rid = flow_quote_chain_leads_reminder_id($thread);
    if ($rid > 0 && $identity['offer'] !== '') {
        $offer = $identity['offer'];
    }
    $remTid = '';
    if ($rid > 0 && function_exists('flow_get_reminder') && function_exists('flow_store')) {
        $rem = flow_get_reminder(flow_store(), $rid);
        if (is_array($rem)) {
            $remTid = trim((string) ($rem['thread_id'] ?? ''));
        }
    }
    $reason = 'not_sent';
    if ($quote !== [] && trim((string) ($quote['date'] ?? $quote['at'] ?? '')) !== '') {
        $reason = 'quoted';
    } elseif ((int) ($msg['backfilled'] ?? $stored['backfilled'] ?? 0) === 1) {
        $reason = 'backfilled';
    } elseif (!empty($labels['needs_review'])) {
        $reason = 'needs_review';
    } elseif (count((array) ($thread['messages'] ?? [])) > 1) {
        $reason = 'not_new';
    } elseif (function_exists('flow_inkorg_sales_block_reason') && flow_inkorg_sales_block_reason($msg) !== '') {
        $reason = 'sales_block';
    } elseif (flow_quote_chain_duplicate_block($thread, $msg)) {
        $reason = 'duplicate';
    } elseif (!flow_lead_is_lead($thread, $msg)) {
        $reason = 'not_lead';
    } elseif ($rid < 1 && $productOffer !== '' && $rawOffer !== '' && $rawOffer !== $productOffer) {
        $reason = 'offer_mismatch';
    } else {
        $set = flow_auto_settings();
        $from = mb_strtolower(trim((string) ($msg['from'] ?? '')));
        $company = function_exists('flow_inkorg_thread_company') ? flow_inkorg_thread_company($thread) : flow_company_fallback();
        $known = $identity['offer'] !== '' ? $identity['offer'] : ($productOffer !== '' ? $productOffer : $rawOffer);
        if (function_exists('flow_no_email_missing') && flow_no_email_missing($thread, $msg)) {
            $reason = 'no_email';
        } elseif (empty($set['quote_enabled'])) {
            $reason = 'quote_off';
        } elseif (!empty($set['only_from']) && !in_array($from, (array) $set['only_from'], true)) {
            $reason = 'only_from';
        } elseif ($company !== 'hq' && $company !== 'branch') {
            $reason = 'company';
        } elseif (!flow_auto_offer_is($known)) {
            $reason = 'missing_product';
        } elseif ($rid < 1) {
            $reason = 'no_reminder';
        }
    }

    $why = $reason === 'duplicate' ? flow_quote_chain_duplicate_why($thread, $msg) : ['duplicate_why' => '', 'sent_log_id' => 0, 'duplicate_thread' => ''];

    return [
        'id' => $tid,
        'reason' => $reason,
        'offer' => $offer,
        'product_offer' => $productOffer,
        'seller' => $identity['seller'],
        'template' => $identity['template'],
        'reminder_id' => $rid,
        'reminder_thread' => $remTid !== '' ? 1 : 0,
        'quoted' => $reason === 'quoted' ? 1 : 0,
        'duplicate_why' => $why['duplicate_why'],
        'sent_log_id' => $why['sent_log_id'],
        'duplicate_thread' => $why['duplicate_thread'],
    ] + flow_autooffer_diag_xai($labels);
}

/** xAI:s råa reason, primary_product och confidence. Inga nycklar. */
function flow_autooffer_diag_xai(array $labels): array
{
    $raw = is_array($labels['xai_raw'] ?? null) ? $labels['xai_raw'] : [];
    $case = is_array($labels['case_class'] ?? null) ? $labels['case_class'] : [];
    $primary = trim((string) ($raw['primary_product'] ?? ''));
    if ($primary === '') {
        $primary = trim((string) ($case['primary_product'] ?? ''));
    }
    $reason = trim((string) ($raw['reason'] ?? ''));
    if ($reason === '') {
        $reason = trim((string) ($labels['reason'] ?? ''));
    }
    $confidence = array_key_exists('confidence', $raw)
        ? (int) $raw['confidence']
        : (int) ($labels['confidence'] ?? 0);

    return [
        'xai_reason' => mb_substr($reason, 0, 200),
        'xai_primary_product' => mb_substr($primary, 0, 80),
        'xai_confidence' => max(0, min(100, $confidence)),
    ];
}

/** @param array<string, mixed> $in @return list<string> */
function flow_autooffer_diag_ids(array $in): array
{
    $ids = [];
    foreach (['threads', 'ids', 'thread_ids'] as $key) {
        if (!array_key_exists($key, $in)) {
            continue;
        }
        $raw = $in[$key];
        if (is_string($raw)) {
            $raw = preg_split('/[\s,]+/', $raw) ?: [];
        }
        if (!is_array($raw)) {
            continue;
        }
        foreach ($raw as $one) {
            if (!is_scalar($one)) {
                continue;
            }
            $id = trim((string) $one);
            if ($id !== '' && !in_array($id, $ids, true)) {
                $ids[] = $id;
            }
        }
    }

    return $ids;
}

function flow_autooffer_diag(array $in): array
{
    $asked = flow_autooffer_diag_ids($in);
    $tid = trim((string) ($in['thread'] ?? $in['thread_id'] ?? $in['id'] ?? ''));
    $rows = [];
    if ($asked !== []) {
        foreach ($asked as $id) {
            $thread = function_exists('flow_inkorg_resend_thread') ? flow_inkorg_resend_thread($id) : null;
            if (!is_array($thread)) {
                $rows[] = [
                    'id' => $id,
                    'reason' => 'missing',
                    'offer' => '',
                    'product_offer' => '',
                    'seller' => '',
                    'template' => '',
                    'reminder_id' => 0,
                    'reminder_thread' => 0,
                    'quoted' => 0,
                    'duplicate_why' => '',
                    'sent_log_id' => 0,
                    'duplicate_thread' => '',
                ];
                continue;
            }
            $rows[] = flow_autooffer_diag_row($thread);
        }

        return [
            'ok' => true,
            'dry' => 1,
            'sent' => 0,
            'would_send' => false,
            'threads' => $rows,
        ];
    }
    foreach (flow_inkorg_threads() as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        if ($tid !== '' && (string) ($thread['id'] ?? '') !== $tid) {
            continue;
        }
        if ($tid === '' && (string) ($thread['status'] ?? '') === 'closed') {
            continue;
        }
        $rows[] = flow_autooffer_diag_row($thread);
        if ($tid !== '' || count($rows) >= 50) {
            break;
        }
    }

    return [
        'ok' => true,
        'dry' => 1,
        'sent' => 0,
        'would_send' => false,
        'threads' => $rows,
    ];
}
