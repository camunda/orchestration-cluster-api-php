<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

/**
 * The shared retry state of one job command (complete, fail, throw error) while
 * {@see \Camunda\Orchestration\Worker\JobActionClient} sends it (issue #198).
 *
 * A job command is retried at two layers: {@see RetryMiddleware} resends it when the
 * server certainly did not apply it (429, 503, refused connection), and the action client
 * resends it after an unknown outcome (504, 502, 500, timeout). While a scope is active the
 * middleware takes its attempt budget and lease cutoff from here, so both layers together
 * send at most `maxAttempts` requests and never resend an unfenced command past the cutoff.
 *
 * PHP runs one request at a time per process and the action client is synchronous, so a
 * single active scope per process is enough.
 *
 * @internal
 */
final class JobCommandRetryScope
{
    private static ?self $active = null;

    /** Physical requests sent so far, by either layer. */
    private int $sent = 0;

    /** Requests dropped at the lease cutoff before they were sent. */
    private int $dropped = 0;

    /**
     * Whether the request now being prepared was already counted by {@see recordSend()}
     * (the retry middleware counts before handing it on). False in a stack without the
     * retry middleware, where the action client counts the request after it returns.
     */
    private bool $pendingCounted = false;

    /** Whether an earlier request of this command had an unknown outcome. */
    private bool $outcomeUnknown = false;

    /**
     * @param int $maxAttempts Total requests allowed for the command, including the first.
     * @param int|null $cutoffMs Epoch ms after which no request may follow an unknown outcome;
     *        null when the command may be resent at any time (fenced, or `completeJob`).
     * @param \Closure(): int $clock Current time in epoch milliseconds.
     * @param \Closure(int): void $sleep Waits the given milliseconds.
     */
    public function __construct(
        public readonly int $maxAttempts,
        public readonly ?int $cutoffMs,
        private readonly \Closure $clock,
        private readonly \Closure $sleep,
    ) {
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    /**
     * Run `$body` with this scope active.
     *
     * @template T
     * @param callable(): T $body
     * @return T
     */
    public function run(callable $body): mixed
    {
        $previous = self::$active;
        self::$active = $this;
        try {
            return $body();
        } finally {
            self::$active = $previous;
        }
    }

    /** Record that a request is about to be sent (counted before it reaches the transport). */
    public function recordSend(): void
    {
        ++$this->sent;
        $this->pendingCounted = true;
    }

    /** Record a request that was sent without being counted beforehand. */
    public function recordUncountedSend(): void
    {
        ++$this->sent;
        $this->pendingCounted = false;
    }

    /** The request being prepared goes to the transport: its pre-count (if any) stands. */
    public function dispatched(): void
    {
        $this->pendingCounted = false;
    }

    /**
     * Record a request dropped before it reached the transport (the lease cutoff passed
     * while it was being prepared), taking back its send count only if it was pre-counted.
     */
    public function cancelSend(): void
    {
        if ($this->pendingCounted) {
            $this->sent = max(0, $this->sent - 1);
            $this->pendingCounted = false;
        }
        ++$this->dropped;
    }

    /** Requests the middleware handled for this command: sent plus dropped before sending. */
    public function handled(): int
    {
        return $this->sent + $this->dropped;
    }

    public function sent(): int
    {
        return $this->sent;
    }

    public function markOutcomeUnknown(): void
    {
        $this->outcomeUnknown = true;
    }

    /** Whether the budget allows another request. */
    public function hasBudget(): bool
    {
        return $this->sent < $this->maxAttempts;
    }

    /**
     * Wait `$delayMs`, then report whether another request may be sent now: the budget
     * allows it and, after an unknown outcome, the lease cutoff has not passed. Checked
     * after the wait, so an overslept backoff cannot send past the cutoff.
     */
    public function waitAndMaySend(int $delayMs): bool
    {
        if (!$this->hasBudget() || !$this->withinCutoff($delayMs)) {
            return false;
        }
        ($this->sleep)($delayMs);

        return $this->withinCutoff(0);
    }

    /**
     * Whether a request may go out right now: always before any unknown outcome, after one
     * only while the lease cutoff has not passed. Checked right before sending, after any
     * work that can block (an OAuth token refresh), so it cannot push a retry past the cutoff.
     */
    public function maySendNow(): bool
    {
        return $this->withinCutoff(0);
    }

    private function withinCutoff(int $afterMs): bool
    {
        return !$this->outcomeUnknown || $this->cutoffMs === null || ($this->clock)() + $afterMs < $this->cutoffMs;
    }
}
