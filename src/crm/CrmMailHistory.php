<?php

declare(strict_types=1);

/**
 * Klassning steg 2: inkorgens mejlhistorik (inkorg_messages, inbox_sent). Alla frågor med tenant_id = ? och LIMIT.
 * Ämnesrader läses ur row_json bara i minnet och sparas aldrig. Avvikelse från planen: «samma domän flera gånger» räknas
 * på kontaktens egna adresser (ingen LIKE-skanning på domän).
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmRules.php';
require_once dirname(__DIR__) . '/Inbox/Repository/MessageRepository.php';
require_once dirname(__DIR__) . '/inbox_sent/InboxSentRepository.php';

const CRM_INVOICE_WORDS = ['faktura', 'invoice', 'betalning', 'betalningspåminnelse', 'kreditnota'];
const CRM_LEAD_WORDS = ['förfrågan', 'offertförfrågan', 'lead', 'offert'];

function crm_subject_has(string $subject, array $words): bool
{
    $s = mb_strtolower($subject);
    foreach ($words as $w) {
        if (str_contains($s, $w)) {
            return true;
        }
    }

    return false;
}

/**
 * Mejlfakta per kontakt, läst i batchar. Delas med Grok-steget.
 *
 * @param array<string, list<string>> $emails kontakt-id => adresser (gemener)
 * @return array<string, array{in: int, out: int, invoice: int, lead: int, subjects: list<string>}>
 */
function crm_history_facts(PDO $pdo, int $tenant, array $emails): array
{
    $facts = [];
    $byAddr = [];
    foreach ($emails as $id => $list) {
        $facts[(string) $id] = ['in' => 0, 'out' => 0, 'invoice' => 0, 'lead' => 0, 'subjects' => []];
        foreach ($list as $a) {
            $byAddr[strtolower($a)][] = (string) $id;
        }
    }
    $threads = [];
    foreach (array_chunk(array_keys($byAddr), 100) as $chunk) {
        foreach (crm_rules_try(static fn (): array => flow_inbox_messages($pdo)->crmMessagesFrom($tenant, $chunk)) as $r) {
            $json = json_decode((string) $r['row_json'], true);
            $subject = is_array($json) ? (string) ($json['subject'] ?? '') : '';
            foreach (array_unique($byAddr[strtolower((string) $r['from_addr'])] ?? []) as $id) {
                $f = &$facts[$id];
                ++$f['in'];
                $f['invoice'] += crm_subject_has($subject, CRM_INVOICE_WORDS) ? 1 : 0;
                $f['lead'] += crm_subject_has($subject, CRM_LEAD_WORDS) ? 1 : 0;
                if ($subject !== '' && count($f['subjects']) < 3) {
                    $f['subjects'][] = $subject;
                }
                unset($f);
                if ((string) $r['thread_id'] !== '') {
                    $threads[(string) $r['thread_id']][$id] = true;
                }
            }
        }
    }
    foreach (array_chunk(array_keys($threads), 100) as $chunk) {
        foreach (crm_rules_try(static fn (): array => flow_inbox_sent_repo($pdo)->crmCountByThread($tenant, $chunk)) as $r) {
            foreach (array_keys($threads[(string) $r['thread_id']] ?? []) as $id) {
                $facts[(string) $id]['out'] += (int) $r['n'];
            }
        }
    }

    return $facts;
}

/**
 * @param array{in: int, out: int, invoice: int, lead: int, subjects: list<string>} $f
 * @return array{relation: string, confidence: int, reason: string}|null
 */
function crm_classify_history(array $f): ?array
{
    if ($f['in'] > 0 && $f['out'] === 0 && $f['invoice'] > 0) {
        return ['relation' => 'leverantör', 'confidence' => 75, 'reason' => 'Skickar bara fakturor och betalningsmejl till oss'];
    }
    if ($f['lead'] >= 2) {
        return ['relation' => 'partner', 'confidence' => 70, 'reason' => 'Återkommande förfrågningar från samma avsändare'];
    }

    return null;
}
