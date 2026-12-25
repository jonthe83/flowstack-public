<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * All SQL för e-signeringens kopplingar (esign_links) och för listornas läsning av signatärer. Tenant kommer alltid från
 * flow_tenant_param(), aldrig från indata. En rad med signer_id > 0 pekar på signatärens kontakt, en rad med signer_id = 0
 * på dokumentets affär. Rader raderas aldrig: removed_at döljer dem. Rör inte fullmakt_docs, signerade PDF:er eller esign_events.
 */
final class FlowEsignLinkRepository
{
    public function __construct(private PDO $pdo)
    {
    }

    /** Skapar tabellen när appen får köra DDL. Deployen kör annars schemat. */
    private function ensure(): void
    {
        if (function_exists('flow_schema_ddl_allowed') && flow_schema_ddl_allowed()) {
            flow_ensure_esign_links($this->pdo, (string) $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? 'mysql' : 'sqlite');
        }
    }

    /**
     * Ersätter dokumentets kontaktkopplingar.
     *
     * @param array<int, string> $contacts signatär-id => kontakt-id
     */
    public function replaceContacts(string $docToken, array $contacts): void
    {
        $this->ensure();
        flow_pdo_transaction($this->pdo, static function (PDO $tx) use ($docToken, $contacts): void {
            $now = date('Y-m-d H:i:s');
            $tx->prepare('UPDATE esign_links SET removed_at = ? WHERE tenant_id = ? AND doc_token = ? AND signer_id > 0 AND removed_at IS NULL')
                ->execute([$now, flow_tenant_param(), $docToken]);
            $add = $tx->prepare('INSERT INTO esign_links (tenant_id, doc_token, signer_id, contact_id, created_at) VALUES (?, ?, ?, ?, ?)');
            foreach ($contacts as $signerId => $contactId) {
                $add->execute([flow_tenant_param(), $docToken, $signerId, $contactId, $now]);
            }
        });
    }

    public function setDeal(string $docToken, int $dealId): void
    {
        $this->ensure();
        flow_pdo_transaction($this->pdo, static function (PDO $tx) use ($docToken, $dealId): void {
            $now = date('Y-m-d H:i:s');
            $tx->prepare('UPDATE esign_links SET removed_at = ? WHERE tenant_id = ? AND doc_token = ? AND signer_id = 0 AND removed_at IS NULL')
                ->execute([$now, flow_tenant_param(), $docToken]);
            $tx->prepare('INSERT INTO esign_links (tenant_id, doc_token, signer_id, deal_id, created_at) VALUES (?, ?, 0, ?, ?)')
                ->execute([flow_tenant_param(), $docToken, $dealId, $now]);
        });
    }

    /** @return list<array{signer_id:int,contact_id:string,deal_id:int}> */
    public function forDoc(string $docToken): array
    {
        return array_map(
            static fn (array $r): array => ['signer_id' => (int) $r['signer_id'], 'contact_id' => (string) $r['contact_id'], 'deal_id' => (int) $r['deal_id']],
            $this->read('SELECT signer_id, contact_id, deal_id FROM esign_links WHERE tenant_id = ? AND doc_token = ? AND removed_at IS NULL ORDER BY id' . flow_sql_limit_clause(60), [$docToken])
        );
    }

    /**
     * Dokumenttoken per kontakt, senast kopplade först.
     *
     * @param list<string> $contactIds
     * @return array<string, list<string>>
     */
    public function tokensForContacts(array $contactIds, int $limit = 500): array
    {
        if ($contactIds === []) {
            return [];
        }
        $out = [];
        $marks = implode(',', array_fill(0, count($contactIds), '?'));
        foreach ($this->read('SELECT contact_id, doc_token FROM esign_links WHERE tenant_id = ? AND contact_id IN (' . $marks . ') AND removed_at IS NULL ORDER BY id DESC' . flow_sql_limit_clause($limit), $contactIds) as $r) {
            $out[(string) $r['contact_id']][(string) $r['doc_token']] = (string) $r['doc_token'];
        }

        return array_map('array_values', $out);
    }

    /** @return list<string> dokumenttoken för affären, senast kopplade först */
    public function tokensForDeal(int $dealId): array
    {
        return array_values(array_unique(array_map('strval', array_column(
            $this->read('SELECT doc_token FROM esign_links WHERE tenant_id = ? AND deal_id = ? AND removed_at IS NULL ORDER BY id DESC' . flow_sql_limit_clause(100), [$dealId]),
            'doc_token'
        ))));
    }

    /** @return list<string> dokument där adressen är inbjuden (även köad: då sätts aldrig sent_at) och varken har signerat eller nekat */
    public function tokensWaitingOn(string $email): array
    {
        $email = strtolower($email);
        $tokens = array_values(array_unique(array_map('strval', array_column(
            $this->read(
                "SELECT doc_token FROM esign_signers WHERE tenant_id = ? AND LOWER(email) = ? AND role <> 'viewer'"
                . " AND (sent_at <> '' OR EXISTS (SELECT 1 FROM esign_events e WHERE e.tenant_id = ? AND e.doc_token = esign_signers.doc_token"
                . " AND e.signer_id = esign_signers.id AND e.event = 'queued'))"
                . " AND signed_at = '' AND declined_at = '' AND status NOT IN ('signed', 'declined') ORDER BY id DESC" . flow_sql_limit_clause(200),
                [$email, flow_tenant_param()]
            ),
            'doc_token'
        ))));
        // Frågan ser inte vilken adress inbjudan gick till: den som bytts in med Redigera utan nytt utskick väntar inte.
        $waiting = array_filter($this->signersByDoc($tokens), static fn (array $signers): bool => array_filter(
            $signers,
            static fn (array $s): bool => strtolower(trim((string) $s['email'])) === $email && self::isWaiting($s)
        ) !== []);

        return array_values(array_filter($tokens, static fn (string $t): bool => isset($waiting[$t])));
    }

    /** Signatären är inbjuden på sin nuvarande adress och har varken signerat eller nekat. @param array<string, mixed> $s rad ur signersByDoc */
    public static function isWaiting(array $s): bool
    {
        return (string) $s['role'] !== 'viewer' && ((string) $s['sent_at'] !== '' || $s['invited_at'] !== '')
            && (string) $s['signed_at'] === '' && (string) $s['declined_at'] === ''
            && !in_array(strtolower((string) $s['status']), ['signed', 'declined'], true);
    }

    /**
     * Signatärerna för listans dokument, två frågor per 80 dokument. invited_at är första inbjudan till signatärens nuvarande
     * adress, eller tomt. Har inbjudan bara gått till en tidigare adress är även sent_at tomt.
     *
     * @param list<string> $tokens
     * @return array<string, list<array<string, mixed>>>
     */
    public function signersByDoc(array $tokens): array
    {
        $out = [];
        foreach (array_chunk($tokens, 80) as $chunk) {
            $marks = implode(',', array_fill(0, count($chunk), '?'));
            $rows = $this->read('SELECT id, doc_token, name, email, role, status, sent_at, opened_at, viewed_at, signed_at, declined_at FROM esign_signers WHERE tenant_id = ? AND doc_token IN (' . $marks . ') ORDER BY order_no, id', $chunk);
            $invited = $this->invitedAt($chunk, $marks, array_column($rows, 'email', 'id'));
            foreach ($rows as $r) {
                $at = $invited[(string) $r['doc_token']][(int) $r['id']] ?? null;
                // Tomt: bara en tidigare adress är inbjuden. Saknas händelser (äldre dokument) gäller sent_at.
                $out[(string) $r['doc_token']][] = ($at === '' ? ['sent_at' => ''] : []) + $r + ['invited_at' => (string) $at];
            }
        }

        return $out;
    }

    /**
     * Första inbjudan till signatärens nuvarande adress. Återkallat dokument börjar om från nästa inbjudan.
     *
     * @param list<string> $tokens
     * @param array<int, string> $emails signatär-id => nuvarande adress
     * @return array<string, array<int, string>> token => signatär-id => tid, eller tomt när bara en tidigare adress är inbjuden
     */
    private function invitedAt(array $tokens, string $marks, array $emails): array
    {
        $out = [];
        foreach ($this->read('SELECT doc_token, signer_id, event, at, detail FROM esign_events WHERE tenant_id = ? AND doc_token IN (' . $marks . ") AND event IN ('sent', 'resent', 'queued', 'revoked') ORDER BY id", $tokens) as $r) {
            $token = (string) $r['doc_token'];
            $signer = (int) $r['signer_id'];
            if ($r['event'] === 'revoked') {
                unset($out[$token]);
                continue;
            }
            // Adressen står först i detail. Äldre queued har bara en text som börjar med Köad. Annat är kopior, notiser och återkallelser.
            $to = strtolower(explode(' ', (string) $r['detail'])[0]);
            if (str_contains($to, '@') && $to !== strtolower(trim((string) ($emails[$signer] ?? '')))) {
                $out[$token][$signer] ??= '';
            } elseif (str_contains($to, '@') || ($r['event'] === 'queued' && str_starts_with((string) $r['detail'], 'Köad'))) {
                $out[$token][$signer] = ($out[$token][$signer] ?? '') ?: (string) $r['at'];
            }
        }

        return $out;
    }

    /**
     * Läsning med tenant_id som första parameter. Saknad tabell (före migreringen) ger tomt, aldrig ett fel på sidan.
     *
     * @param list<mixed> $args
     * @return list<array<string, mixed>>
     */
    private function read(string $tenantSql, array $args): array
    {
        try {
            $st = $this->pdo->prepare($tenantSql);
            $st->execute(array_merge([flow_tenant_param()], array_values($args)));

            return array_values($st->fetchAll(PDO::FETCH_ASSOC));
        } catch (PDOException) {
            return [];
        }
    }
}

function flow_esign_link_repo(PDO $pdo): FlowEsignLinkRepository
{
    return new FlowEsignLinkRepository($pdo);
}
