<?php

declare(strict_types=1);

require_once __DIR__ . '/../shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Utskickstransport för PR 3b.
 *
 * FlowMailTransport::send(FlowMailMessage): FlowMailResult
 *   result: ok, providerMessageId, retryAfter, permanentError, httpStatus, error
 * FlowMailTransport::name(): string
 * FlowMailTransport::rateLimits(): array{per_second:int, per_minute:int, per_day:int}
 * FlowMailTransport::supportsHeaders(): bool
 *
 * FlowMailWebhookNormalizer::verify(array{headers:array<string,string>, body:string}): bool
 * FlowMailWebhookNormalizer::normalize(array): list<array{
 *   type:string, email:string, provider_message_id:string, campaign_id:int,
 *   recipient_id:int, at:string, raw_reason:string
 * }>
 * type: delivered|bounce_hard|bounce_soft|complaint|open|click|unsubscribe
 *
 * Fabrik: flow_mail_transport(), flow_mail_webhook(string $provider)
 */

final class FlowMailMessage
{
    /**
     * @param array<string, string> $headers
     * @param array<string, scalar> $metadata
     */
    public function __construct(
        public string $to,
        public string $toName,
        public string $fromEmail,
        public string $fromName,
        public string $replyTo,
        public string $subject,
        public string $html,
        public string $text,
        public array $headers,
        public array $metadata,
        public string $tag = '',
        public string $stream = 'broadcast',
    ) {
    }
}

final class FlowMailResult
{
    /** $uncertain: anropet gick ut och svaret uteblev, så mejlet kan ha skickats. Försöks inte igen. */
    public function __construct(
        public bool $ok,
        public string $providerMessageId,
        public ?int $retryAfter,
        public bool $permanentError,
        public int $httpStatus,
        public string $error = '',
        public bool $uncertain = false,
    ) {
    }
}

interface FlowMailTransport
{
    public function name(): string;

    /** @return array{per_second:int, per_minute:int, per_day:int} */
    public function rateLimits(): array;

    public function supportsHeaders(): bool;

    public function send(FlowMailMessage $message): FlowMailResult;
}

interface FlowMailWebhookNormalizer
{
    public function name(): string;

    /** @param array{headers?:array<string,string>, body?:string} $request */
    public function verify(array $request): bool;

    /**
     * @param array<string, mixed> $payload
     * @return list<array{type:string, email:string, provider_message_id:string, campaign_id:int, recipient_id:int, at:string, raw_reason:string}>
     */
    public function normalize(array $payload): array;
}

/**
 * Visningsnamn i ett adressfält: ASCII-namn med specialtecken (komma, kolon m.fl.) citeras, annars bryts raden.
 * Icke-ASCII lämnas orörd (SMTP kodar det som encoded-word, övriga tar UTF-8).
 */
function flow_mail_quote_name(string $name): string
{
    if (preg_match('/[^\x20-\x7E]/', $name) === 1 || preg_match('/[()<>\[\]:;@\\\\,."]/', $name) !== 1) {
        return $name;
    }

    return '"' . addcslashes($name, '"\\') . '"';
}
