<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);
require_once __DIR__ . '/contract.php';

/** Gör ingenting: inga anrop, ingen skrivning. Alla metoder ger ok=false/'off'. */
final class FlowOffMailProvider implements FlowMailProvider, FlowCalendarProvider, FlowContactsProvider
{
    /** @return array{ok: false, error: 'off'} */
    private function off(): array
    {
        return ['ok' => false, 'error' => 'off'];
    }

    public function id(): string
    {
        return 'off';
    }

    public function capabilities(): array
    {
        return [];
    }

    public function sendsNatively(): bool
    {
        return false;
    }

    public function ensureWatch(array $acct): array
    {
        return $this->off();
    }

    public function pollNew(array $acct, int $maxPages): array
    {
        return $this->off();
    }

    public function fetchMessage(array $acct, string $id): array
    {
        return $this->off();
    }

    public function send(array $acct, array $out): array
    {
        return $this->off();
    }

    public function reply(array $acct, string $id, array $out): array
    {
        return $this->off();
    }

    public function createReplyDraft(array $acct, string $id, array $out): array
    {
        return $this->off();
    }

    public function listEvents(array $acct, string $fromIso, string $toIso): array
    {
        return $this->off();
    }

    public function upsertEvent(array $acct, array $event): array
    {
        return $this->off();
    }

    public function deleteEvent(array $acct, string $eventId): array
    {
        return $this->off();
    }

    public function deltaEvents(array $acct, array $cursor): array
    {
        return $this->off();
    }

    public function listContacts(array $acct, array $cursor): array
    {
        return $this->off();
    }
}
