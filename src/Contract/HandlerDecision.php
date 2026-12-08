<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * Which job command, if any, follows a handler (`Decide_Handler` in the Ada contract).
 *
 * @internal
 */
final class HandlerDecision
{
    /**
     * @param 'none'|'complete'|'fail'|'throw' $command
     * @param 'apply'|'leave'|'skipLedger'|'commandError' $reason
     * @param 'none'|'complete'|'fail'|'throw' $suppressed
     */
    public function __construct(
        public readonly string $command,
        public readonly int $retries,
        public readonly string $reason,
        public readonly string $suppressed,
    ) {
    }

    /**
     * @param 'returned'|'raised'|'commandError' $outcome
     * @param 'complete'|'leave'|'fail'|'throw' $kind
     * @param int $askedRetries Retries the handler asked for; `-1` means `jobRetries - 1`.
     */
    public static function decide(
        string $outcome,
        string $kind = 'complete',
        bool $ledgerTerminal = false,
        int $jobRetries = 1,
        int $askedRetries = -1,
    ): self {
        if ($ledgerTerminal && !($outcome === 'returned' && $kind === 'leave')) {
            $suppressed = $outcome !== 'returned' ? 'fail' : match ($kind) {
                'complete' => 'complete',
                'throw' => 'throw',
                default => 'fail',
            };

            return new self('none', 0, 'skipLedger', $suppressed);
        }
        if ($outcome === 'commandError') {
            return new self('none', 0, 'commandError', 'none');
        }
        if ($outcome === 'raised') {
            return new self('fail', self::failRetries(-1, $jobRetries), 'apply', 'none');
        }

        return match ($kind) {
            'complete' => new self('complete', 0, 'apply', 'none'),
            'leave' => new self('none', 0, 'leave', 'none'),
            'throw' => new self('throw', 0, 'apply', 'none'),
            'fail' => new self('fail', self::failRetries($askedRetries, $jobRetries), 'apply', 'none'),
        };
    }

    private static function failRetries(int $asked, int $jobRetries): int
    {
        return $asked >= 0 ? $asked : max(0, $jobRetries - 1);
    }
}
