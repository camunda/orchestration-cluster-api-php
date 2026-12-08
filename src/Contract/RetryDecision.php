<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * The outcome of {@see Retry::step()}.
 *
 * @internal
 */
final class RetryDecision
{
    /**
     * @param 'done'|'retry'|'giveUp' $action
     * @param 'none'|'exhausted'|'outcomeUnknown'|'notFound'|'terminal' $reason
     */
    public function __construct(
        public readonly string $action,
        public readonly string $reason,
        public readonly int $delayMs,
        public readonly int $nextAttempt,
    ) {
    }

    public function isRetry(): bool
    {
        return $this->action === 'retry';
    }
}
