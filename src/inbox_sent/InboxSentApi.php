<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/InboxSentDomain.php';

/**
 * inbox.sent_log. Bara läsning. Anropar domänen, inte förrådet.
 * Inget utskick.
 */

/**
 * @param array<string, mixed> $in
 * @return array{ok:bool,rows:list<array<string,mixed>>}
 */
function flow_inbox_sent_log(array $in): array
{
    $GLOBALS['_FLOW_INBOX_SENT_CACHE'] = null;
    $domain = mb_strtolower(trim((string) ($in['domain'] ?? '')));
    $day = trim((string) ($in['date'] ?? ''));
    $onlyMismatch = !empty($in['mismatch']) && (string) $in['mismatch'] !== '0';
    $rows = [];
    $threads = function_exists('flow_inkorg_threads') ? flow_inkorg_threads() : [];
    foreach ($threads as $thread) {
        if (!is_array($thread)) {
            continue;
        }
        $tid = (string) ($thread['id'] ?? '');
        $customer = function_exists('flow_norm_email')
            ? flow_norm_email((string) ($thread['customer_email'] ?? ''))
            : mb_strtolower(trim((string) ($thread['customer_email'] ?? '')));
        foreach (flow_lead_quote_messages($thread) as $m) {
            $to = '';
            foreach (function_exists('flow_auto_emails_in') ? flow_auto_emails_in((string) ($m['to'] ?? '')) : [] as $addr) {
                $to = $addr;
                break;
            }
            if ($to === '') {
                $to = mb_strtolower(trim((string) ($m['to'] ?? '')));
            }
            if ($to === '' || !str_contains($to, '@')) {
                continue;
            }
            $when = (string) ($m['received_at'] ?? $m['sent_at'] ?? $m['date'] ?? '');
            if ($day !== '' && !str_starts_with($when, $day)) {
                continue;
            }
            $toDom = function_exists('flow_lead_email_domain') ? flow_lead_email_domain($to) : '';
            if ($domain !== '') {
                $okDom = function_exists('flow_auto_domain_aligned')
                    ? flow_auto_domain_aligned($toDom, $domain)
                    : $toDom === $domain;
                if (!$okDom) {
                    continue;
                }
            }
            $pdfs = flow_lead_sent_pdf_names($m);
            $mismatch = flow_lead_source_blocked($to) || $customer === '' || $to !== $customer;
            if ($onlyMismatch && !$mismatch) {
                continue;
            }
            $who = flow_inbox_sent_for_message($tid, $when, $thread);
            $rows[] = [
                'thread_id' => $tid,
                'to' => $to,
                'from' => (string) ($m['from'] ?? ''),
                'subject' => (string) ($m['subject'] ?? ''),
                'pdf' => $pdfs,
                'date' => $when,
                'mismatch' => $mismatch,
                'via' => $who['via'],
                'actor' => $who['actor'],
            ];
        }
    }
    foreach (flow_inbox_sent_unmatched() as $extra) {
        $when = (string) ($extra['created_at'] ?? '');
        if ($day !== '' && !str_starts_with($when, $day)) {
            continue;
        }
        if ($domain !== '') {
            continue;
        }
        $rows[] = [
            'thread_id' => (string) ($extra['thread_id'] ?? ''),
            'to' => '',
            'from' => (string) ($extra['from_addr'] ?? ''),
            'subject' => '',
            'pdf' => [],
            'date' => $when,
            'mismatch' => false,
            'via' => (string) ($extra['via'] ?? 'unknown'),
            'actor' => (string) ($extra['actor'] ?? 'unknown'),
            'kind' => (string) ($extra['kind'] ?? ''),
            'outcome' => (string) ($extra['outcome'] ?? ''),
            'channel' => (string) ($extra['channel'] ?? ''),
        ];
    }
    return ['ok' => true, 'rows' => $rows];
}
