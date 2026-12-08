<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * Worker activation slots (`Worker_Slot_State` in camunda/orchestration-cluster-api-ada
 * `src/camunda_contract.ads`).
 *
 * `inFlight` counts activated jobs that are not yet settled or lost, against `capacity`
 * (the worker's `maxJobs`). Every transition returns a new state; nothing mutates.
 *
 * @internal
 */
final class SlotState
{
    public function __construct(
        public readonly int $capacity,
        public readonly int $inFlight = 0,
        public readonly bool $stopped = false,
    ) {
        if ($capacity < 1 || $inFlight < 0 || $inFlight > $capacity) {
            throw new \InvalidArgumentException("Invalid slot state (capacity $capacity, inFlight $inFlight).");
        }
    }

    public static function make(int $capacity): self
    {
        return new self($capacity);
    }

    public function freeSlots(): int
    {
        return $this->capacity - $this->inFlight;
    }

    /** `min(capacity - inFlight, permitted)`, or 0 once stopped. */
    public function requestedBatchSize(int $permitted): int
    {
        return $this->stopped ? 0 : min($this->freeSlots(), $permitted);
    }

    /**
     * @return array{int, self} The slots taken, and the next state.
     */
    public function reserve(int $count): array
    {
        if ($this->stopped) {
            return [0, $this];
        }
        $taken = min(max(0, $count), $this->freeSlots());

        return [$taken, new self($this->capacity, $this->inFlight + $taken, $this->stopped)];
    }

    /**
     * Release `$count` slots (clamped at 0).
     *
     * @return array{bool, self} Whether the poller should wake now, and the next state.
     */
    public function release(int $count): array
    {
        $next = new self($this->capacity, max(0, $this->inFlight - max(0, $count)), $this->stopped);
        $wake = !$this->stopped && $this->inFlight === $this->capacity && $next->inFlight < $next->capacity;

        return [$wake, $next];
    }

    public function markStopped(): self
    {
        return new self($this->capacity, $this->inFlight, true);
    }

    public function isDrained(): bool
    {
        return $this->stopped && $this->inFlight === 0;
    }
}
