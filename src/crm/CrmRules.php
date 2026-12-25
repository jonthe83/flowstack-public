<?php

declare(strict_types=1);

/**
 * Klassning steg 1: regler. Bara SQL-läsningar (ingen nätverkstrafik), alla med tenant_id = ? och LIMIT.
 * Kontext läses en gång per körning (crm_rules_context), inte per kontakt.
 * Avvikelse från planen: «offert» används inte (offert_logg har bara adress, ingen kontakt-id); order via purchases.contact_id.
 */

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/CrmStore.php';
require_once dirname(__DIR__) . '/orders/OrderRepository.php';
require_once dirname(__DIR__) . '/datarest/DataRestRepository.php';
require_once dirname(__DIR__) . '/bookings/repository.php';

const CRM_FREE_MAIL_DOMAINS = ['gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.se', 'outlook.com', 'outlook.se', 'live.com', 'live.se', 'yahoo.com', 'yahoo.se', 'icloud.com', 'me.com', 'telia.com', 'comhem.se', 'bredband.net', 'spray.se', 'msn.com', 'protonmail.com', 'proton.me'];

function crm_email_domain(string $email): string
{
    $at = strrpos($email, '@');

    return $at === false ? '' : strtolower(trim(substr($email, $at + 1)));
}

function crm_is_free_mail_domain(string $domain): bool
{
    return in_array($domain, CRM_FREE_MAIL_DOMAINS, true);
}

/** Som crm_rules_rows, för repositoryanrop: kastar frågan (tabell saknas) ⇒ tom lista. @return list<array<string, mixed>> */
function crm_rules_try(callable $query): array
{
    try {
        return $query();
    } catch (PDOException) {
        return [];
    }
}

/** Frågan kastar (tabell saknas) ⇒ tom lista; en tenant utan t.ex. purchases har då inga order. @param list<mixed> $args @return list<array<string, mixed>> */
function crm_rules_rows(PDO $pdo, string $sql, array $args): array
{
    try {
        $st = $pdo->prepare($sql);
        $st->execute($args);

        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (PDOException) {
        return [];
    }
}

/**
 * @param list<array{id: string, owner_email?: string}> $contacts
 * @return array{own: array<string, true>, emails: array<string, list<string>>, order_ids: array<string, true>, booking_ids: array<string, true>, lead_emails: array<string, true>}
 */
function crm_rules_context(PDO $pdo, int $tenant, array $contacts): array
{
    $own = [];
    foreach (crm_rules_rows($pdo, 'SELECT host FROM tenant_domains WHERE tenant_id = ? LIMIT 200', [$tenant]) as $r) {
        $host = strtolower((string) $r['host']);
        $own[$host] = true;
        if (str_starts_with($host, 'flow.')) {
            $own[substr($host, 5)] = true; // flow.acme.example ⇒ acme.example (bara flow.-konventionen; acme.co.uk ger aldrig co.uk)
        }
    }
    foreach (crm_rules_rows($pdo, 'SELECT email_normalized FROM auth_login_emails WHERE tenant_id = ? LIMIT 500', [$tenant]) as $r) {
        $d = crm_email_domain((string) $r['email_normalized']);
        if ($d !== '' && !crm_is_free_mail_domain($d)) {
            $own[$d] = true;
        }
    }
    $ids = [];
    $emails = [];
    foreach ($contacts as $c) {
        $id = (string) $c['id'];
        $ids[] = $id;
        $e = strtolower(trim((string) ($c['owner_email'] ?? '')));
        $emails[$id] = $e !== '' ? [$e] : [];
    }
    $orderIds = [];
    $bookingIds = [];
    $leadEmails = [];
    foreach (array_chunk($ids, 200) as $chunk) {
        foreach (crm_rules_try(static fn (): array => crm_contacts($pdo)->crmEmailsFor($tenant, $chunk)) as $r) {
            $emails[(string) $r['contact_id']][] = strtolower((string) $r['email']);
        }
        // countsForContacts läser aktuell tenant (flow_tenant_param) och räknar bara levande ordrar; vid annan tenant hoppar vi över steget.
        $counts = flow_tenant_param() === $tenant
            ? crm_rules_try(static fn (): array => flow_order_repository()->countsForContacts($pdo, $chunk))
            : [];
        foreach ($counts as $cid => $n) {
            if ((int) $n > 0) {
                $orderIds[(string) $cid] = true;
            }
        }
        // Bokningar: bara kärnkund (aldrig tenant 1/flow), samma tenantvakt; varken raderade eller avbokade räknas (repots LIVE tar bara bort deleted).
        $bookings = $tenant !== 1 && flow_tenant_param() === $tenant
            ? crm_rules_try(static fn (): array => flow_booking_repository($pdo)->countsActiveForContacts($chunk))
            : [];
        foreach ($bookings as $cid => $n) {
            if ((int) $n > 0) {
                $bookingIds[(string) $cid] = true;
            }
        }
    }
    $all = array_values(array_unique(array_merge(...array_values($emails ?: [[]]))));
    foreach (array_chunk($all, 200) as $chunk) {
        foreach (crm_rules_try(static fn (): array => flow_datarest_repo($pdo)->crmLeadEmails($tenant, $chunk)) as $r) {
            $leadEmails[strtolower((string) $r['email'])] = true;
        }
    }

    return ['own' => $own, 'emails' => $emails, 'order_ids' => $orderIds, 'booking_ids' => $bookingIds, 'lead_emails' => $leadEmails];
}

/**
 * @param array{id: string, owner_email?: string} $contact
 * @param array<string, mixed>|null $ctx från crm_rules_context (annars läses den för just denna kontakt)
 * @return array{relation: string, confidence: int, reason: string}|null
 */
function crm_classify_rules(PDO $pdo, int $tenant, array $contact, ?array $ctx = null): ?array
{
    $ctx ??= crm_rules_context($pdo, $tenant, [$contact]);
    $id = (string) $contact['id'];
    $mails = $ctx['emails'][$id] ?? [];
    foreach ($mails as $m) {
        if (isset($ctx['own'][crm_email_domain($m)])) {
            return ['relation' => 'kollega', 'confidence' => 95, 'reason' => 'Mejldomänen är företagets egen'];
        }
    }
    if (isset($ctx['order_ids'][$id])) {
        return ['relation' => 'kund', 'confidence' => 90, 'reason' => 'Har order'];
    }
    if ($tenant !== 1 && isset($ctx['booking_ids'][$id])) {
        return ['relation' => 'kund', 'confidence' => 90, 'reason' => 'Har bokning'];
    }
    foreach ($mails as $m) {
        if (isset($ctx['lead_emails'][$m])) {
            return ['relation' => 'lead', 'confidence' => 85, 'reason' => 'Markerad som lead i inkorgen'];
        }
    }

    return null; // t.ex. gratismejl utan historik: lämnas till nästa steg, aldrig «privat» på gissning
}
