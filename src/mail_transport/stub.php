<?php

declare(strict_types=1);

require_once __DIR__ . '/contract.php';

final class FlowStubTransport implements FlowMailTransport
{
    public int $perSecond = 1000;

    public int $perMinute = 100000;

    public int $perDay = 1000000;

    public bool $keep = true;

    /** @var list<FlowMailMessage> */
    public array $sent = [];

    public int $sentCount = 0;

    /** @var list<FlowMailResult> */
    public array $script = [];

    /** @var null|callable(FlowMailMessage, int): FlowMailResult */
    public $next = null;

    /** @var array<string, int> */
    public array $byEmail = [];

    public function name(): string
    {
        return 'stub';
    }

    public function rateLimits(): array
    {
        return [
            'per_second' => max(1, $this->perSecond),
            'per_minute' => max(1, $this->perMinute),
            'per_day' => max(1, $this->perDay),
        ];
    }

    public function supportsHeaders(): bool
    {
        return true;
    }

    public function send(FlowMailMessage $message): FlowMailResult
    {
        $this->sentCount++;
        $this->byEmail[$message->to] = ($this->byEmail[$message->to] ?? 0) + 1;
        if ($this->keep) {
            $this->sent[] = $message;
        }
        if ($this->script !== []) {
            $next = array_shift($this->script);
            if ($next instanceof FlowMailResult) {
                return $next;
            }
        }
        if (is_callable($this->next)) {
            $made = ($this->next)($message, $this->sentCount);
            if ($made instanceof FlowMailResult) {
                return $made;
            }
        }

        return new FlowMailResult(true, 'stub-' . $this->sentCount, null, false, 202);
    }
}
