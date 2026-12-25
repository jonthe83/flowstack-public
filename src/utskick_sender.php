<?php

declare(strict_types=1);

require_once __DIR__ . '/utskick_gate.php';
require_once __DIR__ . '/people.php';

/**
 * Valbar avsändare per massutskick (newsletter_campaigns.from_email). Logiken ligger här så att ändringarna i
 * nyhetsbrev och render inte krockar med andra PR:er.
 *
 * - Målgrupp «bolag» (audience kind company) med companies.<bolag>.campaign_senders: bara den listan. Standard är
 *   campaign_sender (första adressen).
 * - Målgrupp «bolag» utan campaign_senders och övriga målgrupper («alla», produkt, filter): dagens standard
 *   (flow_utskick_from_email()). Bara målgrupp «bolag» med campaign_senders kan ge andra adresser.
 * - Omskick till icke-öppnare (kind segment med sender_company): samma lista och standard som originalets bolag.
 * - Kampanjen får bara spara en adress som ingår i listan för sin målgrupp. Tomt värde = standard.
 * - Namnet på avsändaren är bolagets mail_name när adressen tillhör ett bolags campaign_senders, annars dagens namn.
 */

/** Bolaget som styr avsändarlistan: kind «company», eller originalets bolag i ett omskick (sender_company). Annars tomt. */
function flow_utskick_audience_company(string $audienceJson): string
{
    $aud = json_decode($audienceJson, true);
    if (!is_array($aud)) {
        return '';
    }

    return match ((string) ($aud['kind'] ?? '')) {
        'company' => trim((string) ($aud['company'] ?? '')),
        'segment' => trim((string) ($aud['sender_company'] ?? '')),
        default => '',
    };
}

/**
 * Tillåtna avsändare för en målgrupp. Ordningen är standarden först.
 *
 * @return list<string>
 */
function flow_utskick_sender_options(string $company = ''): array
{
    $default = flow_utskick_from_email();
    $company = trim($company);
    $ids = flow_utskick_company_ids();
    if ($company !== '' && in_array($company, $ids, true)) {
        $senders = flow_company_campaign_senders($company);
        if ($senders !== []) {
            return $senders;
        }

        return $default !== '' ? [$default] : [];
    }

    return $default !== '' ? [$default] : [];
}

/** Standardavsändaren för en målgrupp: bolagets campaign_sender när bolaget har en lista, annars dagens standard. */
function flow_utskick_sender_default(string $company = ''): string
{
    $company = trim($company);
    if ($company !== '' && in_array($company, flow_utskick_company_ids(), true)) {
        $senders = flow_company_campaign_senders($company);
        if ($senders !== []) {
            return $senders[0];
        }
    }

    return flow_utskick_from_email();
}

/**
 * Avsändaren som ska användas för kampanjen (förhandsvisning, kö och utskick). Den sparade adressen vinner om den
 * är tillåten för målgruppen, annars standarden. Tom eller främmande adress ger standarden.
 *
 * @param array<string, mixed> $campaign
 */
function flow_utskick_campaign_from_email(array $campaign): string
{
    $company = flow_utskick_audience_company((string) ($campaign['audience'] ?? ''));
    $email = strtolower(trim((string) ($campaign['from_email'] ?? '')));
    if ($email !== '' && in_array($email, flow_utskick_sender_options($company), true)) {
        return $email;
    }

    return flow_utskick_sender_default($company);
}

/**
 * Från-namnet för kampanjens avsändare: bolagets mail_name när adressen står i ett bolags campaign_senders,
 * annars dagens namn (FLOW för Flow).
 *
 * @param array<string, mixed> $campaign
 */
function flow_utskick_campaign_from_name(array $campaign): string
{
    $email = flow_utskick_campaign_from_email($campaign);
    if ($email !== '') {
        foreach (flow_utskick_company_ids() as $id) {
            if (in_array($email, flow_company_campaign_senders($id), true)) {
                $name = flow_company_name($id);
                if ($name !== '') {
                    return $name;
                }
            }
        }
    }

    return flow_utskick_from_name();
}

/**
 * Sparning av kampanjens avsändare. Returnerar adressen att lagra ('' = standard), eller null om adressen inte är
 * tillåten för målgruppen. Adressen som är standard för målgruppen lagras som '' så att ändrad standard följer med.
 */
function flow_utskick_sender_for_save(string $raw, string $audienceJson): ?string
{
    $email = strtolower(trim($raw));
    if ($email === '') {
        return '';
    }
    $company = flow_utskick_audience_company($audienceJson);
    if (!in_array($email, flow_utskick_sender_options($company), true)) {
        return null;
    }

    return $email === flow_utskick_sender_default($company) ? '' : $email;
}
