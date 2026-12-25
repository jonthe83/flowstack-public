<?php

declare(strict_types=1);
require_once __DIR__ . '/reminders/ReminderRepository.php';

require_once __DIR__ . '/test_lead_address.php';

require_once __DIR__ . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/quote_outbox.php';
require_once __DIR__ . '/quotes/QuoteEngine.php';
if (is_file(__DIR__ . '/quote_deliver.php')) {
    require_once __DIR__ . '/quote_deliver.php';
}
require_once __DIR__ . '/contacts_inbox_strip.php';
require_once __DIR__ . '/inkorg_auto_seed.php';
require_once __DIR__ . '/Inbox/Repository/RestRepository.php';

require_once __DIR__ . '/inkorg_auto/installningar.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/tillgangar.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/svarsregler.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/drain_budget.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/llm.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/svar_support.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/kundfragor.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/svarsutkast_outlook.php';
require_once __DIR__ . '/inkorg_auto/klassning.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/kontakt_intag.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/pa_meddelande.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/offert_kontroll.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/offert_ko.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/skickat_kallor.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/svar_skicka.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/flodesstatus.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/skicka_offert.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/kopta_leads.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_kallor.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/namn.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_kund.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_agare.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_reparse.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/pamin_grind.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_process.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/quote_chain.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/lead_hook.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/utgaende.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/enable.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/backfill.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/parter.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/stang_offert.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/trad_hookar.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/sent_hold.php'; // uppdelning
require_once __DIR__ . '/inkorg_auto/after.php'; // uppdelning

function flow_auto_send_cap_record(string $rcpt): void
{
    $key = flow_auto_send_cap_key($rcpt);
    $now = time();
    if (flow_inkorg_side_sql()) {
        flow_inkorg_side_cap_record($key, $now);
        return;
    }
    flow_inkorg_locked('auto-send-cap.json', function (?array $d) use ($key, $now) {
        $d = is_array($d) ? $d : ['sends' => []];
        $cut = $now - 30 * 86400;
        $sends = array_values(array_filter((array) ($d['sends'] ?? []), static fn($row): bool => is_array($row) && (int) ($row['at'] ?? 0) >= $cut));
        $sends[] = ['at' => $now, 'rcpt' => $key];
        $d['sends'] = $sends;
        return [true, $d];
    });
}

// Skriver bara SQL (inkorg_side). Filen branch-offer-sends.json skrivs aldrig mer.
function flow_offer_branch_sent_record(string $email, string $offer, string $hsId): void
{
    $key = flow_offer_branch_sent_key($email, $offer);
    $masked = function_exists('flow_lead_mask_email') ? flow_lead_mask_email($email) : '';
    $now = time();
    $row = [
        'at' => date('c', $now),
        'date' => date('Y-m-d H:i', $now),
        'product' => $offer,
        'masked' => $masked,
        'key' => $key,
    ];
    if ($hsId !== '') {
        $row['hs_conversation_id'] = $hsId;
    }
    try {
        flow_inkorg_side_branch_record($row, $now);
    } catch (Throwable $e) {
        // Offerten är redan skickad. Felet loggas, men filen används inte som reserv.
        if (function_exists('flow_log_app_error')) {
            flow_log_app_error('inkorg', 'Filial-offertloggen kunde inte sparas: ' . get_class($e));
        }
    }
}

// Flows Filial-spår (etapp 8d): kunder/flow/inkorg_branch_auto.php, bara för kunder som registrerat modulen i kroken `modules`.
flow_ext_require_module('inkorg_branch_auto.php');

// Flows inkorg och autosvar (etapp 9): kunder/flow/inkorg_flow_regler.php, bara för kunder som registrerat modulen i kroken `modules`.
flow_ext_require_module('inkorg_flow_regler.php');
