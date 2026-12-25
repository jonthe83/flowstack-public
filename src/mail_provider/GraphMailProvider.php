<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contract.php';

/**
 * Tunna omslag runt dagens Graph-funktioner (src/inkorg_graph.php). Ingen logik flyttas.
 * Kräver att inkorg_graph.php redan är laddad (bootstrap), den laddas inte härifrån.
 * Inga sändanrop här: för Graph ligger utskick och utkast kvar i flow_graph_send/flow_graph_reply
 * (src/inkorg_graph.php) och svarsutkast_outlook.php, innanför gaten i tillåtna filer. send(), reply() och
 * createReplyDraft() ger graph_native utan HTTP-anrop. Sömmen för andra leverantörer läggs INNE i
 * flow_graph_send/reply efter gaten i PR5, och Googles sändanrop ska ligga i en tillåten, gatad fil.
 * Kund-gränsen: ensureWatch/pollNew är kundbreda i dag (flow_graph_subscriptions_ensure/flow_graph_delta loopar
 * kundens brevlådor), $acct styr dem inte. pollNew har ingen cursor i signaturen: flow_graph_delta håller sin egen.
 * Brevlådan till fetchMessage tas ur bolagets konfiguration (som flow_graph_ingest_id), aldrig ur $acct ensamt.
 */
final class FlowGraphMailProvider implements FlowMailProvider
{
    private const NATIVE = ['ok' => false, 'error' => 'graph_native', 'sent' => 0];

    public function id(): string
    {
        return 'graph';
    }

    public function capabilities(): array
    {
        // Kalender och kontakter annonseras först när adaptern implementerar FlowCalendarProvider/FlowContactsProvider.
        return ['mail'];
    }

    public function sendsNatively(): bool
    {
        return true;
    }

    /** Sidoeffekt: skapar/förnyar Graph-prenumerationer för HELA kundens brevlådor ($acct styr inte). */
    public function ensureWatch(array $acct): array
    {
        return flow_graph_subscriptions_ensure();
    }

    /** Sidoeffekt: läser in nya mejl i Inkorgen (idempotent, med automatik) för HELA kunden. Returnerar inte meddelandena. */
    public function pollNew(array $acct, int $maxPages): array
    {
        return flow_graph_delta(0, $maxPages);
    }

    /**
     * Samma GET som flow_graph_ingest_id; svaret ({code, body}) i stället för intaget. Brevlådan kommer från bolaget
     * (flow_graph_mailboxes()[company]) och bolaget måste vara pollat (inte graph_poll_skip, t.ex. Help Scout);
     * $acct['address'] måste matcha (skiftlägesokänsligt), annars ok=false utan HTTP. Skillnader mot intaget: ingen
     * ingest, och 404 ger ok=false med code 404 i stället för skipped=gone.
     */
    public function fetchMessage(array $acct, string $id): array
    {
        $company = (string) ($acct['company'] ?? '');
        $box = flow_graph_poll_mailboxes()[$company] ?? '';
        if ($box === '' || $id === '' || strcasecmp($box, trim((string) ($acct['address'] ?? ''))) !== 0) {
            return ['ok' => false, 'error' => 'okänd mejlbox'];
        }
        $sel = 'id,internetMessageId,conversationId,from,toRecipients,ccRecipients,subject,receivedDateTime,body,isDraft,internetMessageHeaders,hasAttachments';
        $r = flow_graph_api('GET', 'users/' . rawurlencode($box) . '/messages/' . rawurlencode($id) . '?$select=' . $sel, null, ['Prefer: outlook.body-content-type="text"']);
        if ((int) $r['code'] !== 200) {
            return ['ok' => false, 'code' => (int) $r['code'], 'error' => flow_graph_public_error($r)];
        }

        return ['ok' => true, 'message' => $r['body']];
    }

    /** Graph skickar inte härifrån: se klassens docblock. */
    public function send(array $acct, array $out): array
    {
        return self::NATIVE;
    }

    public function reply(array $acct, string $id, array $out): array
    {
        return self::NATIVE;
    }

    public function createReplyDraft(array $acct, string $id, array $out): array
    {
        return self::NATIVE;
    }
}
