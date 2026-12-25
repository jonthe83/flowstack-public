<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/shield.php';
flow_deny_if_direct(__FILE__);

require_once __DIR__ . '/AiProvider.php';

/** Deterministisk mock: samma prompt ger samma svar och kostnad. Ingen nätverkskod, ingen slumpning. */
final class MockAiProvider implements AiProvider
{
    public function complete(AiRequest $request): AiResult
    {
        $in = (int) ceil(strlen($request->prompt) / 4);
        $out = match ($request->kind) {
            'summarize' => 60,
            'reply_suggest' => 120,
            default => 80,
        };
        $cost = $request->costHintOre !== null ? max(1, $request->costHintOre) : max(1, intdiv($in + $out, 10));

        return new AiResult('MOCK: ' . $request->kind . ' ' . substr(sha1($request->prompt), 0, 8), $in, $out, $cost);
    }
}
