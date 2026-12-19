<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * The client-scoped "credentials rejected" state shared by all of a client's workers
 * (`Auth_Backoff_State` in the Ada contract). A 401 / 403 enters it and opens a window of
 * `baseMs`, doubling to `capMs` on every further rejection; at most one activation probe is
 * allowed per window, and any successful request clears it. It logs once on entry, once on
 * exit, and optionally every `reminderMs` (`0` = never) while rejected. No jitter: one probe
 * per shared window already de-synchronises the workers. Time is an argument.
 *
 * @internal
 */
final class AuthBackoff
{
    private const STREAK_MAX = 100;
    private const GATE_MS_MAX = 1000000000;

    public function __construct(
        public readonly int $baseMs = 2000,
        public readonly int $capMs = 60000,
        public readonly int $reminderMs = 0,
        public readonly bool $isRejected = false,
        public readonly int $streak = 0,
        public readonly int $windowMs = 0,
        public readonly int $windowStartMs = 0,
        public readonly bool $probeTaken = false,
        public readonly int $lastLogMs = 0,
    ) {
        if ($baseMs < 1 || $baseMs > $capMs || $reminderMs < 0) {
            throw new \InvalidArgumentException('Invalid auth backoff state.');
        }
    }

    public static function make(int $baseMs = 2000, int $capMs = 60000, int $reminderMs = 0): self
    {
        return new self($baseMs, $capMs, $reminderMs);
    }

    /**
     * Apply one event at `$nowMs`.
     *
     * @param 'rejected'|'requestOk'|'transientError'|'probe'|'tick' $event
     * @return array{array{probeAllowed: bool, logRejected: bool, logRecovered: bool, logReminder: bool, waitMs: int}, self}
     */
    public function step(string $event, int $nowMs): array
    {
        $was = $this->isRejected;
        $next = $this;
        $probeAllowed = true;
        $reminder = false;
        switch ($event) {
            case 'rejected':
                $next = $was
                    ? $this->with(
                        true,
                        min(self::STREAK_MAX, $this->streak + 1),
                        $this->windowMs > intdiv($this->capMs, 2) ? $this->capMs : 2 * $this->windowMs,
                        $nowMs,
                        true,
                        $this->lastLogMs,
                    )
                    : $this->with(true, 1, $this->baseMs, $nowMs, true, $nowMs);
                break;
            case 'requestOk':
                $next = $this->with(false, 0, 0, 0, false, $was ? $nowMs : $this->lastLogMs);
                break;
            case 'probe':
                if ($was) {
                    if (!$this->probeTaken || self::elapsedMs($nowMs, $this->windowStartMs) >= $this->windowMs) {
                        $next = $this->with(true, $this->streak, $this->windowMs, $nowMs, true, $this->lastLogMs);
                    } else {
                        $probeAllowed = false;
                    }
                }
                break;
            case 'tick':
                if ($was && $this->reminderMs > 0 && self::elapsedMs($nowMs, $this->lastLogMs) >= $this->reminderMs) {
                    $next = $this->with(true, $this->streak, $this->windowMs, $this->windowStartMs, $this->probeTaken, $nowMs);
                    $reminder = true;
                }
                break;
            case 'transientError':
                break;
        }
        if ($event !== 'probe') {
            $probeAllowed = !$next->isRejected;
        }
        $waitMs = 0;
        if ($next->isRejected) {
            $elapsed = self::elapsedMs($nowMs, $next->windowStartMs);
            $waitMs = $elapsed >= $next->windowMs ? 0 : $next->windowMs - $elapsed;
        }

        return [[
            'probeAllowed' => $probeAllowed,
            'logRejected' => $next->isRejected && !$was,
            'logRecovered' => $was && !$next->isRejected,
            'logReminder' => $reminder,
            'waitMs' => $waitMs,
        ], $next];
    }

    private function with(bool $rejected, int $streak, int $windowMs, int $windowStartMs, bool $probeTaken, int $lastLogMs): self
    {
        return new self($this->baseMs, $this->capMs, $this->reminderMs, $rejected, $streak, $windowMs, $windowStartMs, $probeTaken, $lastLogMs);
    }

    private static function elapsedMs(int $now, int $since): int
    {
        return $now >= $since ? $now - $since : $now + (self::GATE_MS_MAX - $since) + 1;
    }
}
