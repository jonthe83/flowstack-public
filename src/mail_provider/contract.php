<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Gemensam provider-abstraktion för mejl (Graph nu, Google senare). Helt vilande: ingen bootstrap eller befintlig
 * anropare laddar den. Normaliserat meddelande = Graph-formen som flow_graph_ingest_message() redan äter.
 * shortcut: Graph-form som mellanformat, byt till eget format om en tredje provider kommer.
 *
 * $acct är en array med minst: company (bolagsnyckel), address (brevlådan), provider.
 */
interface FlowMailProvider
{
    /** 'graph' | 'google' */
    public function id(): string;

    /** @return list<string> bland 'mail','calendar','contacts' */
    public function capabilities(): array;

    /** true: utskick och utkast ligger kvar i providerns egna, gatade funktioner (Graph: flow_graph_send/reply). send/reply/createReplyDraft ger då graph_native. */
    public function sendsNatively(): bool;

    /** Graph: prenumerationer, kundbredda (sidoeffekt). Google: no-op (polling). @param array<string, mixed> $acct @return array<string, mixed> */
    public function ensureWatch(array $acct): array;

    /**
     * Pollar efter nytt. Sidoeffekt, inte en läsning: leverantören läser in nya mejl i Inkorgen (idempotent, med
     * automatik) och returnerar INTE meddelandena. Graph (flow_graph_delta) gör det för hela kunden, $acct styr inte.
     * Ingen cursor i signaturen: leverantören håller den själv (PR7 kontrollerar att det räcker för Google per konto).
     * @param array<string, mixed> $acct @return array<string, mixed>
     */
    public function pollNew(array $acct, int $maxPages): array;

    /** Normaliserat meddelande (Graph-formen). Brevlådan avgörs av bolaget i $acct, adressen ska bara matcha. Bilagor hämtas on demand och sparas aldrig. @param array<string, mixed> $acct @return array<string, mixed> */
    public function fetchMessage(array $acct, string $id): array;

    /**
     * Sändsömmen. Ingen provider skickar härifrån i PR1: ingen utskicksväg får finnas utanför de tillåtna, gatade
     * filerna. Graph ger ['ok'=>false,'error'=>'graph_native','sent'=>0]. Framtida leverantörer får bara skicka
     * efter flow_send_guard_gate, anropade inifrån en tillåten, gatad fil. Gäller send(), reply() och createReplyDraft().
     *
     * @param array<string, mixed> $acct
     * @param array<string, mixed> $out to, subject, text, cc, attachments (färdiga Graph-bilagor)
     * @return array<string, mixed> ok, via, from eller ok=false, error
     */
    public function send(array $acct, array $out): array;

    /** Se send(): bara efter gaten. @param array<string, mixed> $acct @param array<string, mixed> $out to, cc, text, attachments, strip_cc @return array<string, mixed> */
    public function reply(array $acct, string $id, array $out): array;

    /** Se send(): bara efter gaten. Skapar bara ett utkast. @param array<string, mixed> $acct @param array<string, mixed> $out to, html @return array<string, mixed> */
    public function createReplyDraft(array $acct, string $id, array $out): array;
}

/** Kalender per provider. Bara signaturer i den här PR:en (ingen implementation utöver Off). */
interface FlowCalendarProvider
{
    /** @param array<string, mixed> $acct @return array<string, mixed> */
    public function listEvents(array $acct, string $fromIso, string $toIso): array;

    /** @param array<string, mixed> $acct @param array<string, mixed> $event @return array<string, mixed> */
    public function upsertEvent(array $acct, array $event): array;

    /** @param array<string, mixed> $acct @return array<string, mixed> */
    public function deleteEvent(array $acct, string $eventId): array;

    /** @param array<string, mixed> $acct @param array<string, mixed> $cursor @return array<string, mixed> */
    public function deltaEvents(array $acct, array $cursor): array;
}

/** Kontakter per provider, läsande. Bara signatur i den här PR:en. */
interface FlowContactsProvider
{
    /** @param array<string, mixed> $acct @param array<string, mixed> $cursor @return array<string, mixed> */
    public function listContacts(array $acct, array $cursor): array;
}
