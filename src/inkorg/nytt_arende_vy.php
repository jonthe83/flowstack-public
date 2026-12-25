<?php

declare(strict_types=1);

if (!function_exists('flow_deny_if_direct')) {
    require_once dirname(__DIR__, 2) . '/shield.php';
}
flow_deny_if_direct(__FILE__);

/**
 * Dialogen Nytt ärende (ersätter Nytt mejl). Ämne och text skapar ärendet. Texten blir intern anteckning (förval),
 * eller utskick till kund bara vid kind=reply (flow_inkorg_case_new_text). Inga bilagor, ingen CC.
 */

/**
 * Förifyllning från kontaktkortet: index.php?p=inkorg&nytt=<contact_id>. Tom array om kontakten inte finns
 * hos denna tenant eller ligger i ett bolag användaren saknar (ingen förifyllning, ingen öppen dialog).
 *
 * @return array{contact_id?: string, to?: string, name?: string, company?: string}
 */
function flow_inkorg_newcase_prefill(string $cid): array
{
    $cid = trim($cid);
    if ($cid === '' || !function_exists('flow_kontakt_fetch')) {
        return [];
    }
    $contact = flow_kontakt_fetch($cid);
    if (!is_array($contact) || !flow_inkorg_contact_in_scope($contact)) {
        return [];
    }
    $emails = flow_inkorg_contact_emails($contact);
    $view = flow_contacts_sole_view_from_contact($contact);
    $out = [
        'to' => $emails[0] ?? '',
        'name' => mb_substr(trim((string) ($view['name'] ?? '')), 0, 120),
        'company' => (string) (flow_normalize_company($contact['company'] ?? null) ?? ''),
    ];
    // Utan e-post finns ingen mottagare att förifylla: kontakt_id sätts då inte (den måste höra till vald adress).
    if ($emails !== []) {
        $out['contact_id'] = $cid;
    }

    return $out;
}

/**
 * Länk till dialogen från kontaktkortet. Tom sträng när användaren inte kan skapa ärenden (inget bolag, skrivskyddat).
 */
function flow_inkorg_newcase_url(string $cid, string $company): string
{
    if (!function_exists('flow_inkorg_compose_companies')) {
        return '';
    }
    $fromCos = array_values(array_filter(flow_inkorg_compose_companies(), 'flow_inkorg_company_live'));
    if ($fromCos === []) {
        return '';
    }
    // Inkorgen öppnas på kontaktens bolag, eller första tillåtna om kontakten saknar bolag.
    $target = in_array($company, $fromCos, true) ? $company : $fromCos[0];
    if (!flow_inkorg_company_manual($target)) {
        return '';
    }

    return flow_url('index.php?p=inkorg&box=' . rawurlencode($target) . '&nytt=' . rawurlencode($cid));
}

/**
 * Dialogen. Skickar bara till åtgärden inkorg.case_new (samma form som övriga inkorg-åtgärder).
 * $pre: förifyllning (contact_id, to, name, company). $open: visa direkt (kontaktkortets länk).
 *
 * @param array<string, string> $pre
 */
function flow_inkorg_newcase_dialog_html(array $pre = [], bool $open = false): string
{
    $fromCos = array_values(array_filter(flow_inkorg_compose_companies(), 'flow_inkorg_company_live'));
    if ($fromCos === [] || (function_exists('flow_inkorg_box_readonly') && flow_inkorg_box_readonly())) {
        return '';
    }
    $box = flow_inkorg_box();
    $selected = in_array((string) ($pre['company'] ?? ''), $fromCos, true) ? (string) $pre['company'] : $box;
    $fromOpts = '';
    foreach ($fromCos as $fromCo) {
        $fromOpts .= '<option value="' . e($fromCo) . '"' . ($fromCo === $selected ? ' selected' : '') . '>' . e(flow_company_contact_email($fromCo)) . '</option>';
    }
    try {
        // Tenantens egna SES-adresser som extra avsändare (inget nytt val utan adresser eller SES-konfig).
        require_once dirname(__DIR__) . '/ses_outbound.php';
        foreach (array_keys(flow_ses_outbound_user_senders(flow_inkorg_compose_companies())) as $sesAddr) {
            $fromOpts .= '<option value="' . e('ses:' . $sesAddr) . '">' . e($sesAddr) . '</option>';
        }
    } catch (Throwable) {
    }
    $cid = (string) ($pre['contact_id'] ?? '');
    $name = (string) ($pre['name'] ?? '');
    $h = '<dialog id="ix-newcase" class="ix-newmail" aria-labelledby="ix-nc-title"' . ($open ? ' data-ix-autoopen="1"' : '') . '>'
        . '<form class="ix-nc-form" method="post" autocomplete="off" action="' . e(flow_url('index.php?p=inkorg')) . '">' . flow_csrf_field()
        . '<input type="hidden" name="action" value="inkorg.case_new">'
        . '<input type="hidden" name="send_key" value="' . e(bin2hex(random_bytes(8))) . '">'
        . '<input type="hidden" name="contact_id" value="' . e($cid) . '" data-nc-contact>'
        . '<h3 id="ix-nc-title">Nytt ärende</h3>'
        . '<label>Från <select name="company">' . $fromOpts . '</select></label>'
        . '<div class="ix-nc-to"><label for="ix-nc-to-in">Till</label>'
        . '<input id="ix-nc-to-in" type="text" name="to" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="ix-nc-hits" autocomplete="off" autocapitalize="off" spellcheck="false" inputmode="email" enterkeyhint="search" required maxlength="191" value="' . e((string) ($pre['to'] ?? '')) . '" placeholder="Namn eller e-post, minst 2 tecken">'
        . '<ul role="listbox" id="ix-nc-hits" class="ix-nc-hits" aria-label="Kontakter" hidden></ul>'
        . '<p class="ix-nc-picked" data-nc-picked>' . ($name !== '' && $cid !== '' ? 'Kontakt: ' . e($name) : '') . '</p></div>'
        . '<label>Ämne <input type="text" name="subject" required maxlength="300" placeholder="Kort rubrik"></label>'
        . '<div class="ix-ctabs ix-nc-kind" role="radiogroup" aria-label="Intern anteckning eller skicka till kund">'
        . '<label class="ix-tab"><input type="radio" name="kind" value="note" checked><span>Intern anteckning</span></label>'
        . '<label class="ix-tab"><input type="radio" name="kind" value="reply"><span>Skicka till kund</span></label>'
        . '</div>'
        . '<label>Text <textarea name="body" rows="5" maxlength="20000" placeholder="Intern anteckning – syns bara för kollegor…"></textarea></label>'
        . '<p class="ix-saved" data-newmail-saved aria-live="polite"></p>'
        . '<p class="ix-nc-err" data-nc-error role="alert" hidden></p>'
        . '<div class="ix-dl"><button type="button" class="ix-btn" data-nc-cancel>Avbryt</button><button class="ix-btn is-primary" type="submit">Skapa ärende</button></div>'
        . '</form></dialog>';

    return $h;
}
