<?php

declare(strict_types=1);

/**
 * Kontakt vid intag: varje inkommande icke-spam-ärende ger en kontakt på kundens e-post.
 *
 * Anropas en gång per meddelande från flow_auto_on_message_run (try/catch, stoppar aldrig intaget).
 * Skriver bara via kontaktregistrets ordinarie väg (flow_contacts_sole_inflow_upsert, fill_blanks_only):
 * saknad kontakt skapas, befintlig får bara tomma fält fyllda, inget skrivs över. Ingen påminnelse,
 * inget utskick, inga nätverksanrop och inga xAI-anrop. Svaret innehåller aldrig persondata.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/** Spam avgörs av klassningen (type Skräp / intent skrap), annars av förkontrollen och nyhetsbrevsregeln. */
function flow_inkorg_kontakt_intag_spam(array $msg): bool
{
    $l = (array) ($msg['labels'] ?? []);
    if ((string) ($l['type'] ?? '') === 'Skräp' || (string) ($l['intent'] ?? '') === 'skrap') {
        return true;
    }
    if (function_exists('flow_inkorg_spam_precheck') && flow_inkorg_spam_precheck($msg) !== null) {
        return true;
    }

    return function_exists('flow_inkorg_klassning_newsletter') && flow_inkorg_klassning_newsletter($msg);
}

/** Egen-, system-, plattforms- eller noreply-adress ger aldrig en kontakt. */
function flow_inkorg_kontakt_intag_blocked(string $email): bool
{
    if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
        return true;
    }
    if (function_exists('flow_inkorg_address_blocked') && flow_inkorg_address_blocked($email)) {
        return true;
    }
    if (function_exists('flow_kontakt_address_blocked') && flow_kontakt_address_blocked($email)) {
        return true;
    }
    if (function_exists('flow_inkorg_mailbox_address') && flow_inkorg_mailbox_address($email)) {
        return true;
    }

    return preg_match('/^(no-?reply|donotreply|do-not-reply|mailer-daemon|postmaster|webmaster)([.+_-]|$)/', (string) strstr($email, '@', true)) === 1;
}

/** Kundens adress: formulärets E-post-fält när avsändaren är en formulär-/plattformsadress, annars avsändaren. */
function flow_inkorg_kontakt_intag_email(array $msg, array $cust): string
{
    $from = flow_norm_email((string) ($msg['from'] ?? ''));
    if ($from !== '' && !flow_inkorg_kontakt_intag_blocked($from) && !(function_exists('flow_form_service_sender') && flow_form_service_sender($from))) {
        $envelope = flow_norm_email((string) ($msg['envelope_from'] ?? ''));
        // Kuvertet har redan bytts mot kunden (flow_form_sender_apply): avsändaren är då kundens adress.
        if ($envelope === '' || $envelope === $from || flow_inkorg_kontakt_intag_blocked($envelope)) {
            return $from;
        }
    }
    $form = flow_norm_email((string) ($cust['email'] ?? ''));
    if ($form !== '' && !flow_inkorg_kontakt_intag_blocked($form) && !(function_exists('flow_form_service_sender') && flow_form_service_sender($form))) {
        return $form;
    }

    return '';
}

/**
 * @param array<string,mixed> $thread
 * @param array<string,mixed> $msg
 * @return array{action:string,why:string}
 */
function flow_inkorg_kontakt_intag(array $thread, array $msg): array
{
    $skip = static fn (string $why): array => ['action' => 'skipped', 'why' => $why];
    if (!function_exists('flow_contacts_sole') || !flow_contacts_sole() || !function_exists('flow_contacts_sole_inflow_upsert')) {
        return $skip('kontaktregistret av');
    }
    if (!empty($msg['deleted']) || (string) ($msg['direction'] ?? '') === 'out') {
        return $skip('inte inkommande');
    }
    $l = (array) ($msg['labels'] ?? []);
    // Klassning (kontroll): intaget kan köra on_message oklassat, men klassningskön (klassning.php) kör om on_message efter klassningen. Är försöken slut går meddelandet vidare på spamvakten.
    if (!empty($l['unclassified']) && !(function_exists('flow_auto_classify_exhausted') && flow_auto_classify_exhausted($l))) {
        return $skip('oklassad');
    }
    if (flow_inkorg_kontakt_intag_spam($msg)) {
        return $skip('skräp');
    }
    $cust = function_exists('flow_lead_customer') ? flow_lead_customer($msg) : [];
    $email = flow_inkorg_kontakt_intag_email($msg, $cust);
    if ($email === '') {
        return $skip('ingen kundadress');
    }
    // Före flow_lead_intake_hint: den kan själv skapa kontakten via flow_lead_send_recipient.
    // Partscachen nycklas på e-post utan tenant: töms så att uppslaget aldrig ärver en annan tenants träff.
    if (function_exists('flow_contacts_sole_cache_forget')) {
        flow_contacts_sole_cache_forget();
    }
    $before = function_exists('flow_contacts_sole_party_id') ? flow_contacts_sole_party_id($email, '') : '';
    $beforeRow = $before !== '' && function_exists('flow_kontakt_get') ? flow_kontakt_get($before) : null;
    $tid = trim((string) ($thread['id'] ?? $msg['thread_id'] ?? ''));
    $hint = function_exists('flow_lead_intake_hint')
        ? flow_lead_intake_hint($msg, $cust, $tid, '')
        : ['name' => (string) ($cust['name'] ?? ''), 'phone' => (string) ($cust['phone'] ?? ''), 'address' => (string) ($cust['address'] ?? '')];
    $custEmail = flow_norm_email((string) ($cust['email'] ?? ''));
    // Telefon och adress hör bara till kunden när de står i kundens eget mejl: annars hellre inget än fel.
    $own = $custEmail === '' || $custEmail === $email;
    $name = trim((string) ($hint['name'] ?? ''));
    if ($name === '' && $own) {
        $fromName = trim((string) ($msg['from_name'] ?? ''));
        $name = ($fromName !== '' && !str_contains($fromName, '@')
            && !(function_exists('flow_auto_unresolved_name') && flow_auto_unresolved_name($fromName))) ? $fromName : '';
    }
    // Uppslaget görs på e-post och namn ENBART: telefon, gata, postnummer och ort följer inte med,
    // så flow_kontakt_find kan aldrig träffa en annan person via gata eller telefon (unik mailadress = en kontakt).
    $phone = trim((string) ($hint['phone'] ?? ''));
    $address = trim((string) ($hint['address'] ?? ''));
    $postal = trim((string) ($hint['postal_code'] ?? ''));
    $city = trim((string) ($hint['city'] ?? ''));
    $lookup = [
        'name' => $name,
        'email' => $email,
        'fill_blanks_only' => true,
        'email_link' => true, // e-posten är nyckeln: samma adress är samma kontakt även om namn skiljer
        'thread_id' => $tid,
    ];

    // Bolagsisolering (kontroll): contacts-lagret läser och skriver per aktuellt bolag (tenant_id), uppslaget kan inte nå en annan tenants kontakt.
    $row = flow_contacts_sole_inflow_upsert($lookup);
    $cid = is_array($row) ? trim((string) ($row['id'] ?? '')) : '';
    if ($cid === '') {
        return $skip((string) ($GLOBALS['_FLOW_KONTAKT_SKIP_REASON'] ?? 'ingen kontakt'));
    }
    if ($tid !== '' && trim((string) ($thread['contact_id'] ?? '')) === '' && function_exists('flow_inkorg_lead_contact_apply')) {
        flow_inkorg_lead_contact_apply($tid, $cid);
    }
    // Andra steget: telefon och adress läggs bara på kontakten som e-posten gav, bara där fältet är tomt.
    $filled = false;
    if ($own && ($phone !== '' || $address !== '' || $postal !== '' || $city !== '')
        && function_exists('flow_kontakt_fill_blanks') && function_exists('flow_kontakt_fill_owner_blanks') && function_exists('flow_kontakter_mutate_ids')) {
        $parsed = $address !== '' && function_exists('flow_kontakt_parse_address') ? flow_kontakt_parse_address($address) : [];
        $addr = [
            'street' => (string) ($parsed['street'] ?? ''),
            'postal_code' => (string) (($parsed['postal'] ?? '') !== '' ? $parsed['postal'] : $postal),
            'city' => (string) (($parsed['city'] ?? '') !== '' ? $parsed['city'] : $city),
        ];
        $normPhone = $phone !== '' ? flow_kontakt_phone($phone) : '';
        $filled = (bool) flow_kontakter_mutate_ids([$cid], static function (array &$contacts) use ($cid, $addr, $normPhone, $phone): bool {
            if (!isset($contacts[$cid]) || !is_array($contacts[$cid])) {
                return false;
            }
            $cur = $contacts[$cid];
            $next = $cur;
            if (trim($addr['street']) !== '' && trim((string) ($cur['street'] ?? '')) === '') {
                $next = flow_kontakt_fill_blanks($next, $addr);
            }
            if ($normPhone !== '' && flow_kontakt_row_phone($next) === '') {
                $have = false;
                foreach ((array) ($next['owners'] ?? []) as $o) {
                    if (is_array($o) && flow_kontakt_phone((string) ($o['phone'] ?? '')) === $normPhone) {
                        $have = true;
                    }
                }
                if (!$have) {
                    $next = flow_kontakt_fill_owner_blanks($next, ['phone' => $phone]);
                }
            }
            if ($next === $cur) {
                return false;
            }
            $next['id'] = $cid;
            $next['updated_at'] = function_exists('flow_now') ? flow_now() : date('Y-m-d H:i:s');
            $contacts[$cid] = $next;

            return true;
        });
    }
    if (!is_array($beforeRow)) {
        return ['action' => 'created', 'why' => 'ny kontakt'];
    }
    $changed = $filled || (string) ($row['updated_at'] ?? '') !== (string) ($beforeRow['updated_at'] ?? '');

    return $changed ? ['action' => 'updated', 'why' => 'tomma fält fyllda'] : ['action' => 'exists', 'why' => 'inget saknas'];
}
