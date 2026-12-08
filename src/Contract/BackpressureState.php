<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * The worker poller's AIMD limit (`Backpressure_State` in the Ada contract). Only
 * `activate` is admitted against it ({@see admits()}); settling RPCs are never gated.
 *
 * @internal
 */
final class BackpressureState
{
    public function __construct(
        public readonly int $minLimit = 8,
        public readonly int $maxLimit = 32,
        public readonly int $currentLimit = 32,
        public readonly int $healthyStreak = 0,
        public readonly int $recoveryWindow = 16,
        public readonly bool $observeOnly = false,
    ) {
        if ($minLimit < 1 || $minLimit > $currentLimit || $currentLimit > $maxLimit
            || $recoveryWindow < 1 || $healthyStreak < 0 || $healthyStreak >= $recoveryWindow
            || ($observeOnly && $currentLimit !== $maxLimit)) {
            throw new \InvalidArgumentException('Invalid backpressure state.');
        }
    }

    public static function make(int $minLimit = 8, int $maxLimit = 32, int $recoveryWindow = 16, bool $observeOnly = false): self
    {
        return new self($minLimit, $maxLimit, $maxLimit, 0, $recoveryWindow, $observeOnly);
    }

    /** `max(1, capacity / 4)`: the default `minLimit` for a worker of `capacity` slots. */
    public static function activationFloor(int $capacity): int
    {
        return max(1, intdiv($capacity, 4));
    }

    public function onBackpressure(): self
    {
        if ($this->observeOnly) {
            return $this;
        }
        $reduced = min($this->currentLimit - 1, intdiv($this->currentLimit * 9 + 5, 10));

        return $this->withLimit(max($this->minLimit, $reduced), $this->healthyStreak);
    }

    public function onHealthy(): self
    {
        if ($this->healthyStreak + 1 >= $this->recoveryWindow) {
            $step = intdiv($this->maxLimit + 3, 4);

            return $this->withLimit(min($this->maxLimit, $this->currentLimit + $step), 0);
        }

        return $this->withLimit($this->currentLimit, $this->healthyStreak + 1);
    }

    /** `rpc` is `activate`, `complete`, `fail` or `throw`. */
    public static function usesBackpressureGate(string $rpc): bool
    {
        return $rpc === 'activate';
    }

    public function admits(string $rpc, int $outstanding): bool
    {
        return !self::usesBackpressureGate($rpc) || $outstanding < $this->currentLimit;
    }

    private function withLimit(int $limit, int $streak): self
    {
        return new self($this->minLimit, $this->maxLimit, $limit, $streak, $this->recoveryWindow, $this->observeOnly);
    }
}
