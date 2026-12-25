<?php

declare(strict_types=1);

/**
 * Inkorgens automatik, behandling av en lead (flow_lead_process).
 *
 * Flyttat oförändrat ur src/inkorg_auto.php (filuppdelning del B, KOM-124). Laddas av fasaden src/inkorg_auto.php.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Leadhantering (Huvudkontor) oberoende av offertbrytaren: kunduppgifter sparas på ärendet,
 * ärendet tilldelas rätt person och en påminnelse skapas med kort länk «mail».
 * $apply=false: bara rapport.
 */
function flow_lead_process(array $thread, bool $apply = true): array
{
    $tid = (string) $thread['id'];
    if (function_exists('flow_hs_import_frozen') && flow_hs_import_frozen($thread)) {
        return ['thread' => $tid, 'lead' => false, 'skipped' => 'helpscout_import'];
    }
    $msg = (array) $thread['first'];
    $l = (array) ($msg['labels'] ?? []);
    // Automatisk påminnelse: bara för mejl mottagna efter tidsgränsen (KOM-118). Läsning (apply=false) rörs inte.
    if ($apply && !flow_inbox_auto_gate_exempt() && !flow_inbox_auto_msg_ok($msg)) {
        return ['thread' => $tid, 'subject' => (string) ($msg['subject'] ?? ''), 'from' => (string) ($msg['from'] ?? ''),
            'lead' => false, 'skipped' => 'före automatikens starttid', 'reminder' => 0, 'sent' => 0];
    }
    if (function_exists('flow_test_lead_fields') && function_exists('flow_test_lead_blocks_reminder')) {
        $hold = flow_test_lead_fields($msg, $thread);
        if (!empty($hold['test']) && flow_test_lead_blocks_reminder((string) ($hold['reason'] ?? ''))) {
            if ($apply && function_exists('flow_test_lead_mark')) {
                flow_test_lead_mark($tid);
            }

            return ['thread' => $tid, 'subject' => (string) ($msg['subject'] ?? ''), 'from' => (string) ($msg['from'] ?? ''),
                'lead' => false, 'skipped' => 'testlead', 'reminder' => 0, 'sent' => 0];
        }
    }
    $salesBlock = flow_inkorg_sales_block_reason($msg);
    if ($salesBlock !== '') {
        if ($apply) {
            flow_inkorg_sales_skip_log((string) $thread['id'], (string) ($l['type'] ?? ''), $salesBlock, 'lead');
        }
        return ['thread' => (string) $thread['id'], 'subject' => (string) ($msg['subject'] ?? ''), 'from' => (string) ($msg['from'] ?? ''),
            'lead' => false, 'skipped' => $salesBlock];
    }
    if (function_exists('flow_inkorg_weply_branch_prepare')) {
        $prepared = flow_inkorg_weply_branch_prepare($thread, $msg);
        $thread = $prepared['thread'];
        $msg = $prepared['msg'];
        $l = (array) ($msg['labels'] ?? []);
    }
    if ($apply) {
        [$msg, $thread] = flow_auto_align_grok_offer($msg, $thread);
        $l = (array) ($msg['labels'] ?? []);
    }
    $company = flow_inkorg_thread_company($thread);
    $out = ['thread' => $tid, 'subject' => (string) ($msg['subject'] ?? ''), 'from' => (string) ($msg['from'] ?? ''), 'company' => $company,
        'status' => (string) $thread['status'], 'assignee' => (string) $thread['assignee'], 'type' => (string) ($l['type'] ?? '')];
    $labelSource = (string) ($l['source'] ?? '');
    $labelConf = (int) ($l['confidence'] ?? 0);
    $unsure = $labelSource === 'none' || !empty($l['needs_review']) || ($labelSource === 'llm' && $labelConf < flow_inkorg_review_min_confidence());
    $formOffer = function_exists('flow_inkorg_form_offer_sure') ? flow_inkorg_form_offer_sure($msg, $l) : '';
    $fromModel = $labelSource === 'llm' && !$unsure;
    $labeled = flow_lead_offer($l, (array) $thread['tags']);
    if ($formOffer !== '') {
        $offer = $formOffer;
        $unsure = false;
    } elseif ($unsure) {
        $offer = '';
    } elseif ($fromModel) {
        $offer = flow_auto_offer_is($labeled) ? $labeled : '';
    } else {
        $formOffer = function_exists('flow_inkorg_form_quote_offer') ? flow_inkorg_form_quote_offer($msg) : '';
        if (flow_auto_offer_is($formOffer)) {
            $offer = $formOffer;
        } else {
            $offer = $labeled;
            if ($offer === '') {
                $offer = flow_lead_infer_offer($msg, (array) $thread['tags']);
            }
        }
    }
    $cust = flow_lead_customer($msg);
    $placeText = function_exists('flow_inkorg_lead_place_text')
        ? flow_inkorg_lead_place_text($thread, $msg)
        : (string) ($cust['address'] ?? '');
    $meabSol = flow_inkorg_branch_sol($company, $offer, $placeText);
    $kimLead = $company === 'branch' && function_exists('flow_branch_hs_kim_thread') && flow_branch_hs_kim_thread($tid);
    if (!empty($thread['deleted']) || !flow_lead_is_lead($thread, $msg) || (!$meabSol && $company !== 'hq' && !$kimLead)) {
        return $out + ['lead' => false];
    }
    if (!flow_auto_offer_is($offer) && flow_inkorg_productless_form_skips_reminder($msg)) {
        return $out + ['lead' => true, 'offer' => $offer, 'customer' => $cust, 'reminder' => 0];
    }
    if ($meabSol) {
        [$pid, $who] = flow_lead_reminder_owner($offer, 'branch');
        $remCompany = 'branch';
    } elseif ($kimLead) {
        [$pid, $who] = flow_inkorg_kundregler_person('branch_kim_person');
        $remCompany = 'branch';
    } else {
        [$pid, $who] = $offer === '' ? flow_inkorg_unknown_lead_owner() : flow_lead_owner($offer, $company);
        $remCompany = 'hq';
    }
    $rem = flow_lead_find_reminder($tid, '');
    $duplicate = false;
    if (!$rem) {
        $dup = flow_lead_recent_customer_reminder((string) ($cust['email'] ?? ''), (string) ($cust['phone'] ?? ''), $tid);
        if (is_array($dup)) {
            $rem = $dup;
            $duplicate = true;
        }
    }
    $out += ['lead' => true, 'offer' => $offer, 'customer' => $cust, 'want_assignee' => $pid,
        'duplicate' => $duplicate,
        'reminder' => $rem ? (int) $rem['id'] : 0, 'wrong_assignee' => $pid !== '' && $out['assignee'] !== $pid];
    if (!$apply || ($offer === '' && $pid === '')) {
        return $out;
    }
    // Förenklad hantering: leadets ärende tilldelas inte automatiskt. $pid (säljaren) styr bara påminnelsen.
    $setAssignee = !(function_exists('flow_inkorg_auto_minimal') ? flow_inkorg_auto_minimal() : true);
    flow_inkorg_thread_write($tid, function (array $t) use ($cust, $pid, $setAssignee) {
        if (!flow_contacts_inbox_strip_flags_on()) {
            $t['lead_customer'] = $cust;
        }
        if ($pid !== '' && $setAssignee) {
            $t['assignee'] = $pid;
        }
        $t['updated_at'] = date('c');
        return $t;
    });
    $out['assigned'] = $setAssignee ? $pid : '';
    if ($cust['email'] !== '' && flow_lead_bought_partner((string) $cust['email'])) {
        $cust['email'] = '';
    }
    $boughtFrom = flow_lead_bought_partner((string) ($msg['from'] ?? '')) || flow_lead_bought_source($msg) !== '';
    if (!$duplicate && ($cust['platform'] !== '' || $boughtFrom) && $cust['email'] === '') {
        $handled = function_exists('flow_no_email_maybe') ? flow_no_email_maybe($thread, $msg, false) : null;
        if (is_array($handled) && (int) ($handled['reminder_id'] ?? 0) > 0) {
            $out['no_email'] = true;
            $out['reminder'] = (int) $handled['reminder_id'];
            $out['reminder_created'] = empty($handled['reused']);
            $loaded = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), (int) $handled['reminder_id']) : null;
            $rem = is_array($loaded) ? $loaded : ['id' => (int) $handled['reminder_id']];
        }
        // no_email avstod eller fick inget id. Påminnelsen ska ändå skapas, annars blir reminder_id 0.
    }
    $phoneRaw = $cust['phone'];
    $phoneStored = '';
    $phoneSkipped = '';
    if ($phoneRaw !== '') {
        $phoneStored = (string) (flow_reminder_phone_from_text($phoneRaw) ?? '');
        if (preg_match('/^\+467\d{8}$/', $phoneStored) !== 1) {
            $phoneSkipped = 'Hoppade över nummer som inte är svenskt mobilnummer.';
            $phoneStored = '';
        }
    }
    $out['phone_skipped'] = $phoneSkipped;
    $emailStored = flow_inkorg_reminder_customer_email($msg);
    if ($emailStored === '') {
        $fallback = mb_strtolower(trim((string) ($cust['email'] ?? '')));
        if ($fallback !== '' && flow_inkorg_reminder_email_ok($fallback)) {
            $emailStored = $fallback;
        }
    }
    $place = flow_inkorg_reminder_place_fields((string) ($cust['address'] ?? ''));
    $contactHint = function_exists('flow_name_address_contact_hint_from_lead')
        ? flow_name_address_contact_hint_from_lead($msg, $cust, $place)
        : [
            'name' => (string) ($cust['name'] ?? ''),
            'address' => (string) ($cust['address'] ?? ''),
            'city' => (string) ($place['ort'] ?? ''),
            'postal_code' => (string) ($place['postal'] ?? ''),
        ];
    $parsedName = trim((string) ($contactHint['name'] ?? ''));
    if ($rem) {
        $out['reminder_created'] = false;
        if (!$duplicate && function_exists('flow_reminder_remember_thread')) {
            flow_reminder_remember_thread(flow_store(), (int) ($rem['id'] ?? 0), $tid);
            $fresh = flow_get_reminder(flow_store(), (int) ($rem['id'] ?? 0));
            if (is_array($fresh)) {
                $rem = $fresh;
            }
        }
        if (flow_auto_offer_is($offer) && function_exists('flow_lead_reminder_apply_owner')) {
            $rem = flow_lead_reminder_apply_owner($rem, $offer, $remCompany, $tid);
        }
        $out['reminder'] = (int) ($rem['id'] ?? 0);
    } elseif (!flow_inkorg_auto_reminder_gate($tid, $thread)) {
        // Ingen offert skickad: ärendet ligger kvar utan påminnelse. Offertvägen skapar den efter utskick.
        $out['reminder'] = 0;
        $out['reminder_created'] = false;
        $out['reminder_skipped'] = 'ingen offert skickad';
        $rem = null;
    } else {
        $label = flow_lead_reminder_product_label($offer);
        if ($label === '') {
            // Tom produkt på ett Huvudkontor-lead är fortfarande «okänd produkt».
            // Spärren för Kontakt Formulär har redan returnerat ovan.
            $label = 'okänd produkt';
        }
        $name = $parsedName !== '' ? $parsedName : ($cust['name'] !== '' ? $cust['name'] : ($cust['email'] !== '' ? $cust['email'] : (string) $msg['from']));
        $via = in_array($cust['platform'], ['wix-forms.com', 'crm.wix.com', flow_company_calc_domain('hq')], true)
            ? 'Formulär via '
            : (in_array($cust['platform'], flow_lead_own_platforms(), true) ? 'Eget lead via ' : 'Köpt lead via ');
        $note = ($cust['platform'] !== '' ? $via . $cust['platform'] . "\n" : '')
            . ($phoneSkipped !== '' ? 'Tel (ogiltigt, ej sparat): ' . $phoneRaw . "\n" : '');
        $note = trim(function_exists('flow_text_drop_duplicate_via_lines') ? flow_text_drop_duplicate_via_lines($note) : $note);
        if (function_exists('flow_inkorg_reminder_seed_note')) {
            $note = flow_inkorg_reminder_seed_note($msg, $thread, $note);
        }
        $addressStored = trim((string) ($place['address'] ?? ''));
        if ($addressStored === '') {
            $addressStored = trim((string) ($contactHint['address'] ?? ''));
        }
        if ($addressStored === '') {
            $addressStored = (string) ($cust['address'] ?? '');
        }
        if (function_exists('flow_name_address_product_title') && flow_name_address_product_title($addressStored)) {
            $addressStored = '';
        }
        $ortStored = trim((string) ($contactHint['city'] ?? ''));
        if ($ortStored === '') {
            $ortStored = (string) ($place['ort'] ?? '');
        }
        $postalStored = trim((string) ($contactHint['postal_code'] ?? ''));
        if ($postalStored === '') {
            $postalStored = (string) ($place['postal'] ?? '');
        }
        $r = flow_create_reminder(flow_store(), $name . ' – ' . $label, flow_today_start(), null, null, [
            'customer' => $name, 'email' => $emailStored, 'phone' => $phoneStored, 'address' => $addressStored,
            'company' => $remCompany, 'who' => $who, 'note' => $note,
            'thread_id' => $tid, 'require_postal' => true, 'ort' => $ortStored, 'postal' => $postalStored,
        ]);
        if (is_array($r) && flow_inkorg_msg_is_test_lead($msg, $thread)) {
            $marked = flow_inkorg_reminder_mark_test($r);
            if (is_array($marked)) {
                $r = $marked;
            }
        }
        $out['reminder'] = (int) ($r['id'] ?? 0);
        $out['reminder_created'] = empty($r['reused']);
        $rem = $r;
        if (is_array($r) && (int) ($r['id'] ?? 0) > 0) {
            $extra = [];
            $ortStored = trim((string) ($contactHint['city'] ?? ''));
            if ($ortStored === '') {
                $ortStored = (string) ($place['ort'] ?? '');
            }
            $postalStored = trim((string) ($contactHint['postal_code'] ?? ''));
            if ($postalStored === '') {
                $postalStored = (string) ($place['postal'] ?? '');
            }
            if ($ortStored !== '') {
                $extra['ort'] = $ortStored;
            }
            if ($postalStored !== '') {
                $extra['postal'] = $postalStored;
            }
            if ($tid !== '') {
                $extra['thread_id'] = $tid;
            }
            if ($extra !== []) {
                $rem = flow_store()->saveReminder((int) $r['id'], $extra);
            }
        }
        if ($phoneSkipped !== '') {
            flow_auto_note($tid, 'Påminnelse skapad. Telefonen «' . $phoneRaw . '» sparades inte: ' . $phoneSkipped);
        }
    }
    if (is_array($rem) && function_exists('flow_lead_sole_upsert')) {
        $soleHint = flow_lead_intake_hint($msg, $cust, $tid, $remCompany);
        // Dubblett: $rem hör till en annan tråd; ingen reservpåminnelse på $tid om kontakten misslyckas.
        flow_lead_sole_upsert($soleHint, empty($out['duplicate']));
    }
    // Ny vanlig påminnelse finns: öppna gamla felrader på tråden stängs (find_reminder hoppar över dem).
    if (!$duplicate && is_array($rem) && (int) ($rem['id'] ?? 0) > 0 && $tid !== '' && function_exists('flow_lead_contact_fail_supersede')) {
        try {
            flow_lead_contact_fail_supersede($tid, (int) $rem['id']);
        } catch (Throwable) {
        }
    }
    // Utan påminnelse (ingen offert skickad) sparas kunden ändå som kontakt på ärendet: offertens kundrad läser den.
    if ((is_array($rem) || !empty($out['reminder_skipped'])) && function_exists('flow_kontakt_attach_reminder')) {
        $attachAddress = trim((string) ($contactHint['address'] ?? ''));
        if ($attachAddress === '') {
            $attachAddress = (string) ($cust['address'] ?? '');
        }
        if (function_exists('flow_name_address_product_title') && flow_name_address_product_title($attachAddress)) {
            $attachAddress = '';
        }
        $attachCity = trim((string) ($contactHint['city'] ?? ''));
        if ($attachCity === '') {
            $attachCity = (string) ($place['ort'] ?? '');
        }
        $attachPostal = trim((string) ($contactHint['postal_code'] ?? ''));
        if ($attachPostal === '') {
            $attachPostal = (string) ($place['postal'] ?? '');
        }
        $attachCompany = function_exists('flow_name_address_company_for_place')
            ? flow_name_address_company_for_place($remCompany, $attachPostal, $attachCity)
            : $remCompany;
        $attachHint = [
            'name' => $parsedName,
            'email' => $emailStored,
            'phone' => $phoneStored !== '' ? $phoneStored : (string) ($rem['phone'] ?? $cust['phone'] ?? ''),
            'address' => $attachAddress,
            'city' => $attachCity,
            'postal_code' => $attachPostal,
            'company' => $attachCompany,
            'require_postal' => true,
        ];
        if (function_exists('flow_lead_classify_contact_hint')) {
            $attachHint = flow_lead_classify_contact_hint($attachHint, $msg);
        }
        if (is_array($rem)) {
            flow_kontakt_attach_reminder(flow_store(), $rem, $attachHint);
        } elseif (!$duplicate && function_exists('flow_kontakt_find_or_create') && function_exists('flow_inkorg_lead_contact_apply')) {
            try {
                // Det som håller ärendet för granskning före offerten är find_or_create med $remCompany och uppslaget påslaget:
                // flow_address_extract markerar adressen «utanför området» (flow_address_mark_review, needs_review). Förut fick den
                // $attachHint['company'], som platsrättas till bolaget där adressen ligger, och blev därför aldrig «utanför området».
                // Kontakten skapas först här (med uppslaget för postnummer och ort); sole_upsert återanvänder den efteråt.
                $made = flow_kontakt_find_or_create([
                    'name' => (string) $attachHint['name'], 'email' => (string) $attachHint['email'], 'phone' => (string) $attachHint['phone'],
                    'address' => (string) $attachHint['address'], 'city' => (string) $attachHint['city'], 'postal_code' => (string) $attachHint['postal_code'],
                    'company' => (string) $remCompany, 'thread_id' => $tid, 'require_postal' => true, 'email_link' => true,
                ], function_exists('flow_lead_classify_attach_flags') ? flow_lead_classify_attach_flags($attachHint)['lookup'] : true, false, true);
                if (function_exists('flow_lead_sole_upsert')) {
                    $soleRow = flow_lead_sole_upsert(flow_lead_intake_hint($msg, $cust, $tid, $remCompany), false);
                    $made = is_array($soleRow) ? $soleRow : $made;
                }
                if (is_array($made) && trim((string) ($made['id'] ?? '')) !== '') {
                    flow_inkorg_lead_contact_apply($tid, trim((string) $made['id']));
                }
            } catch (Throwable $e) {
                unset($e);
            }
        }
    }
    if (is_array($rem) && (int) ($rem['id'] ?? 0) > 0 && function_exists('flow_inkorg_close_open_for_reminder')) {
        $fresh = function_exists('flow_get_reminder') ? flow_get_reminder(flow_store(), (int) $rem['id']) : $rem;
        try {
            $remRow = is_array($fresh) ? $fresh : $rem;
            // Intagstick (#1327): bara kandidaterna, inte hela inkorgen. Offertkön räknas inte hit: close_open_for_reminder
            // returnerar där direkt []. Annars som förut (null).
            $cands = null;
            if (!empty($GLOBALS['_FLOW_TICK']) && (!function_exists('flow_quote_drain_tick_deadline') || flow_quote_drain_tick_deadline() === null)
                && function_exists('flow_inkorg_reminder_candidate_threads') && function_exists('flow_inkorg_thread_one')) {
                $own = flow_inkorg_thread_one($tid);
                $cands = is_array($own) ? flow_inkorg_reminder_candidate_threads($remRow, $own) : null;
            }
            flow_inkorg_close_open_for_reminder($remRow, true, $cands);
        } catch (Throwable $e) {
            unset($e);
        }
    }
    $bound = (int) ($out['reminder'] ?? 0);
    if ($bound > 0) {
        flow_lead_bind_thread_reminder($tid, $bound, empty($out['duplicate']));
    }
    if (flow_contacts_inbox_strip_flags_on()) {
        flow_inkorg_thread_write($tid, static function (array $t) use ($cust): array {
            if (trim((string) ($t['contact_id'] ?? '')) !== '') {
                return function_exists('flow_inkorg_drop_linked_customer_copy')
                    ? flow_inkorg_drop_linked_customer_copy($t)
                    : $t;
            }
            $t['lead_customer'] = $cust;

            return $t;
        });
    }
    return $out;
}
