<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

/**
 * Kontraktet mellan gatewayen och en AI-leverantör. Gatewayen (AiGateway.php) är den enda som anropar en provider.
 * Steg 1 har bara MockAiProvider.
 */
interface AiProvider
{
    /** Får kasta; gatewayen fångar och räknar då ingen förbrukning. */
    public function complete(AiRequest $request): AiResult;
}

/**
 * En förfrågan. Skapas bara av kod, aldrig från formulär eller URL (costHintOre finns bara för tester).
 * $kind är en kort neutral etikett (a-z och _), $refKind/$refId pekar ut posten med id, aldrig med namn eller adress.
 */
final class AiRequest
{
    public function __construct(
        public readonly string $kind,
        public readonly string $prompt,
        public readonly ?int $costHintOre = null,
        public readonly string $refKind = '',
        public readonly string $refId = '',
    ) {
        if (preg_match('/^[a-z_]{1,24}$/', $kind) !== 1) {
            throw new InvalidArgumentException('AiRequest: ogiltig kind.');
        }
        if (preg_match('/^[a-z_]{0,16}$/', $refKind) !== 1 || preg_match('/^[A-Za-z0-9_-]{0,64}$/', $refId) !== 1) {
            throw new InvalidArgumentException('AiRequest: ogiltig referens.');
        }
    }
}

final class AiResult
{
    public function __construct(
        public readonly string $text,
        public readonly int $tokensIn,
        public readonly int $tokensOut,
        public readonly int $costOre,
    ) {
    }
}
