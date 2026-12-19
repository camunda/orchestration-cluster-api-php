<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * Activation pacing of the worker poller (`Poll_State` in the Ada contract). A non-empty
 * batch re-polls at once, an empty poll waits the poll interval, a transient error backs off
 * from `errorBaseMs` doubling to `errorCapMs`, and an auth error (401 / 403) holds at the
 * poll interval while the client-scoped {@see AuthBackoff} paces probes. Waits are an
 * equal-jitter range `[waitMinMs, waitMaxMs]`, floored at the poll interval; the random draw
 * and the sleep stay in the caller.
 *
 * @internal
 */
final class PollState
{
    private const STREAK_MAX = 100;

    /**
     * @param 'immediate'|'empty'|'error'|'authHold' $pacing
     */
    public function __construct(
        public readonly int $pollIntervalMs = 0,
        public readonly int $errorBaseMs = 2000,
        public readonly int $errorCapMs = 60000,
        public readonly int $streak = 0,
        public readonly int $backoffMs = 0,
        public readonly string $pacing = 'immediate',
        public readonly int $waitMinMs = 0,
        public readonly int $waitMaxMs = 0,
    ) {
        if ($errorBaseMs < 1 || $errorBaseMs > $errorCapMs || $pollIntervalMs < 0 || $waitMinMs > $waitMaxMs) {
            throw new \InvalidArgumentException('Invalid poll state.');
        }
    }

    public static function make(int $pollIntervalMs = 0, int $errorBaseMs = 2000, int $errorCapMs = 60000): self
    {
        return new self($pollIntervalMs, $errorBaseMs, $errorCapMs);
    }

    /**
     * `401` and `403` are `auth`; anything else, including other 4xx, is `transient`.
     *
     * @return 'auth'|'transient'
     */
    public static function classifyActivateError(int $status): string
    {
        return $status === 401 || $status === 403 ? 'auth' : 'transient';
    }

    /** Activate again once at least `max(1, capacity / 4)` slots are free. */
    public static function shouldRepoll(SlotState $slots): bool
    {
        return !$slots->stopped && $slots->freeSlots() >= BackpressureState::activationFloor($slots->capacity);
    }

    /** @return array{minMs: int, maxMs: int, pacing: string, ready: bool} */
    public function output(?int $elapsedMs = null): array
    {
        return [
            'minMs' => $this->waitMinMs,
            'maxMs' => $this->waitMaxMs,
            'pacing' => $this->pacing,
            'ready' => $elapsedMs === null ? $this->waitMinMs === 0 : $elapsedMs >= $this->waitMinMs,
        ];
    }

    public function onActivateOk(int $jobs): self
    {
        $floor = $jobs === 0 ? $this->pollIntervalMs : 0;

        return $this->with(0, 0, $jobs === 0 ? 'empty' : 'immediate', $floor, $floor);
    }

    /** @param 'transient'|'auth' $class */
    public function onActivateError(string $class): self
    {
        $floor = $this->pollIntervalMs;
        if ($class === 'auth') {
            return $this->with($this->streak, $this->backoffMs, 'authHold', $floor, $floor);
        }
        if ($this->streak === 0) {
            $next = $this->errorBaseMs;
        } elseif ($this->backoffMs > intdiv($this->errorCapMs, 2)) {
            $next = $this->errorCapMs;
        } else {
            $next = 2 * $this->backoffMs;
        }

        return $this->with(
            min(self::STREAK_MAX, $this->streak + 1),
            $next,
            'error',
            max($floor, $next - intdiv($next, 2)),
            max($floor, $next),
        );
    }

    /** @param 'immediate'|'empty'|'error'|'authHold' $pacing */
    private function with(int $streak, int $backoffMs, string $pacing, int $min, int $max): self
    {
        return new self($this->pollIntervalMs, $this->errorBaseMs, $this->errorCapMs, $streak, $backoffMs, $pacing, $min, $max);
    }
}
