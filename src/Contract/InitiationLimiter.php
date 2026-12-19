<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * The opt-in client-side limiter for initiating calls (`Initiation_Limiter_State` in the
 * Ada contract): a fixed concurrency cap, never adaptive, with an overflow policy of
 * `failFast` or `block` until `maxWaitMs`. Disabled by default, when every acquire is
 * admitted and nothing is counted. Parking and the clock stay in the caller, which asks
 * again with the time it has waited so far. The retry rule of an initiating call is
 * {@see Retry::initiationStep()}.
 *
 * @internal
 */
final class InitiationLimiter
{
    /**
     * @param 'failFast'|'block' $overflow
     */
    public function __construct(
        public readonly bool $enabled = false,
        public readonly int $cap = 256,
        public readonly string $overflow = 'failFast',
        public readonly int $maxWaitMs = 0,
        public readonly int $inFlight = 0,
    ) {
        if ($cap < 1 || $maxWaitMs < 0 || $inFlight < 0 || $inFlight > $cap || (!$enabled && $inFlight !== 0)) {
            throw new \InvalidArgumentException('Invalid initiation limiter state.');
        }
    }

    public static function disabled(): self
    {
        return new self();
    }

    /** @param 'failFast'|'block' $overflow */
    public static function make(int $cap, string $overflow, int $maxWaitMs): self
    {
        return new self(true, $cap, $overflow, $maxWaitMs);
    }

    /**
     * @return array{'admitted'|'wait'|'rejected', self}
     */
    public function acquire(int $waitedMs): array
    {
        if (!$this->enabled) {
            return ['admitted', $this];
        }
        // An expired BLOCK wait is never admitted late, even if a slot just freed.
        if ($this->overflow === 'block' && $waitedMs > 0 && $waitedMs >= $this->maxWaitMs) {
            return ['rejected', $this];
        }
        if ($this->inFlight < $this->cap) {
            return ['admitted', $this->withInFlight($this->inFlight + 1)];
        }
        if ($this->overflow === 'block' && $waitedMs < $this->maxWaitMs) {
            return ['wait', $this];
        }

        return ['rejected', $this];
    }

    public function release(): self
    {
        return $this->inFlight > 0 ? $this->withInFlight($this->inFlight - 1) : $this;
    }

    private function withInFlight(int $inFlight): self
    {
        return new self($this->enabled, $this->cap, $this->overflow, $this->maxWaitMs, $inFlight);
    }
}
