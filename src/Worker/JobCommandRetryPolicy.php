<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Config\CamundaConfiguration;
use Camunda\Orchestration\Config\UnfencedFailAndError;
use Camunda\Orchestration\Contract\Retry;
use Camunda\Orchestration\Http\JobCommandRetryScope;
use Psr\Log\LoggerInterface;

/**
 * When a job command (complete, fail, throw error) whose outcome is unknown is sent again
 * (issue #198).
 *
 * Retries of commands the server certainly did not apply (429, 503, connection refused)
 * happen in the HTTP layer ({@see \Camunda\Orchestration\Http\RetryMiddleware}). This
 * policy covers the unknown outcomes (504, 502, 500, timeout, connection reset after send):
 *
 * | Command      | Lease token present | No lease token                          |
 * |--------------|---------------------|-----------------------------------------|
 * | `completeJob`| retry               | retry                                   |
 * | `failJob`    | retry               | only with {@see UnfencedFailAndError::WithinLease}, until `deadline - leaseMarginMs` |
 * | `throwError` | retry               | same as `failJob`                       |
 *
 * Attempt limit and backoff (exponential with full jitter) are the client's HTTP retry
 * settings (`CAMUNDA_SDK_HTTP_RETRY_*`).
 */
final class JobCommandRetryPolicy
{
    /** @var \Closure(): int */
    private \Closure $clock;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(): float */
    private \Closure $random;

    /**
     * @param int $maxAttempts Total attempts of a command, including the first.
     * @param (\Closure(): int)|null $clock Current time in epoch milliseconds (injectable for tests).
     * @param (\Closure(int): void)|null $sleep Waits the given milliseconds (injectable for tests).
     * @param (\Closure(): float)|null $random Jitter source in [0, 1) (injectable for tests).
     */
    public function __construct(
        public readonly UnfencedFailAndError $unfencedFailAndError = UnfencedFailAndError::Off,
        public readonly int $leaseMarginMs = 2000,
        public readonly int $maxAttempts = 3,
        public readonly int $baseDelayMs = 100,
        public readonly int $maxDelayMs = 2000,
        public readonly ?LoggerInterface $logger = null,
        ?\Closure $clock = null,
        ?\Closure $sleep = null,
        ?\Closure $random = null,
    ) {
        if ($leaseMarginMs < 0) {
            throw new \InvalidArgumentException("leaseMarginMs must be non-negative (got $leaseMarginMs).");
        }
        $this->clock = $clock ?? static fn (): int => (int) floor(microtime(true) * 1000);
        $this->sleep = $sleep ?? static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };
        $this->random = $random ?? static fn (): float => random_int(0, 0x7FFFFFFF) / 0x80000000;
    }

    /**
     * The policy for a client configuration, optionally overridden per job worker.
     *
     * Precedence: worker option, then explicit client configuration, then environment
     * (both already merged into `$config`), then the default `off`.
     */
    public static function fromConfiguration(
        CamundaConfiguration $config,
        ?UnfencedFailAndError $unfencedFailAndError = null,
        ?int $leaseMarginMs = null,
        ?LoggerInterface $logger = null,
    ): self {
        return new self(
            unfencedFailAndError: $unfencedFailAndError ?? $config->jobCommandRetryUnfencedFailAndError,
            leaseMarginMs: $leaseMarginMs ?? $config->jobCommandRetryLeaseMarginMs,
            maxAttempts: max(1, $config->httpRetryMaxAttempts),
            baseDelayMs: max(0, $config->httpRetryBaseDelayMs),
            maxDelayMs: max(0, $config->httpRetryMaxDelayMs),
            logger: $logger,
        );
    }

    /**
     * Whether attempt `$failedAttempt + 1` of a command may be sent after an unknown
     * outcome, and if so after how many milliseconds.
     *
     * The decision is the contract kernel's ({@see Retry::step()}); this adapter supplies
     * the clock behind `withinCutoff` and draws the jitter.
     *
     * @param 'completeJob'|'failJob'|'throwError' $command
     * @param int $deadlineMs The job's lease deadline, in epoch milliseconds.
     * @param int $status The failed attempt's HTTP status; `0` when no response arrived.
     * @return int|null The delay before the next attempt, or null to stop.
     *
     * @internal
     */
    public function nextDelayMs(string $command, bool $fenced, int $deadlineMs, int $failedAttempt, int $status = 0): ?int
    {
        $now = ($this->clock)();
        $cutoffMs = $deadlineMs - $this->leaseMarginMs;
        $decision = Retry::step(
            'jobCommand',
            max(1, $failedAttempt),
            $status,
            true,
            max(1, $this->maxAttempts),
            // Clamp the base down to the configured cap; never raise the cap.
            min($this->baseDelayMs, $this->maxDelayMs),
            $this->maxDelayMs,
            match ($command) {
                'completeJob' => 'complete',
                'failJob' => 'fail',
                'throwError' => 'throw',
            },
            $fenced,
            true,
            $this->unfencedFailAndError === UnfencedFailAndError::WithinLease && $now < $cutoffMs,
        );
        if (!$decision->isRetry()) {
            return null;
        }
        // Full jitter over the kernel's backoff ceiling.
        $delay = (int) floor(($this->random)() * $decision->delayMs);
        if ($command === 'completeJob' || $fenced) {
            return $delay;
        }

        // An unfenced retry must also be sent, after the jitter, before another worker can
        // hold the job.
        return $now + $delay < $cutoffMs ? $delay : null;
    }

    /**
     * The shared retry state for one send of `$command`: the attempt budget both retry
     * layers draw from, and for an unfenced fail/error the lease cutoff
     * (`deadline - leaseMarginMs`) that no request after an unknown outcome may pass.
     *
     * @param 'completeJob'|'failJob'|'throwError' $command
     *
     * @internal
     */
    public function scope(string $command, bool $fenced, int $deadlineMs): JobCommandRetryScope
    {
        return new JobCommandRetryScope(
            maxAttempts: $this->maxAttempts,
            cutoffMs: $command === 'completeJob' || $fenced ? null : $deadlineMs - $this->leaseMarginMs,
            clock: $this->clock,
            sleep: $this->sleep,
        );
    }

    /** @internal */
    public function sleep(int $ms): void
    {
        ($this->sleep)($ms);
    }
}
