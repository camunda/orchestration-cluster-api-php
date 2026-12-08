<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Contract;

/**
 * Status classification, backoff and the per-call retry decision (`Step`) of the Ada
 * contract. Stateless. Jitter, sleep and the clock behind `withinCutoff` stay in the
 * caller. Status `0` is a transport error.
 *
 * @internal
 */
final class Retry
{
    private function __construct()
    {
    }

    public static function isRetryableStatus(int $status): bool
    {
        return \in_array($status, [0, 429, 502, 503, 504], true);
    }

    public static function isBackpressureStatus(int $status): bool
    {
        return $status === 429 || $status === 503;
    }

    /** The server certainly did not apply the job command. */
    public static function isJobCommandRetryable(int $status, bool $requestSent): bool
    {
        return $status === 429 || $status === 503 || ($status === 0 && !$requestSent);
    }

    /** The job command may or may not have been applied. */
    public static function isJobCommandOutcomeUnknown(int $status, bool $requestSent): bool
    {
        return ($status === 0 && $requestSent) || ($status >= 500 && $status !== 503);
    }

    /** `baseMs * 2^(attempt - 1)`, capped at `maxDelayMs`. */
    public static function retryDelayMs(int $attempt, int $baseMs, int $maxDelayMs): int
    {
        if ($baseMs === 0) {
            return 0; // zero never doubles past the cap: answer in O(1)
        }
        $delay = $baseMs;
        for ($i = 2; $i <= $attempt; ++$i) {
            if ($delay > intdiv($maxDelayMs, 2)) {
                return $maxDelayMs;
            }
            $delay *= 2;
        }

        return $delay;
    }

    /**
     * @param 'exhausted'|'outcomeUnknown'|'notFound'|'terminal' $why
     */
    private static function giveUp(int $attempt, string $why): RetryDecision
    {
        return new RetryDecision('giveUp', $why, 0, $attempt);
    }

    /**
     * Decide what follows attempt `$attempt` of a call that ended with `$status`.
     *
     * @param 'ordinary'|'jobCommand' $class
     * @param 'complete'|'fail'|'throw' $command
     */
    public static function step(
        string $class,
        int $attempt,
        int $status,
        bool $requestSent,
        int $maxAttempts,
        int $baseMs,
        int $maxDelayMs,
        string $command = 'complete',
        bool $fenced = false,
        bool $sawUnknown = false,
        bool $withinCutoff = false,
    ): RetryDecision {
        if ($status >= 200 && $status <= 299) {
            return new RetryDecision('done', 'none', 0, $attempt);
        }
        $retryNow = static fn (): RetryDecision => new RetryDecision('retry', 'none', self::retryDelayMs($attempt, $baseMs, $maxDelayMs), $attempt + 1);
        $mayRetry = $attempt < $maxAttempts;

        if ($class === 'jobCommand') {
            if ($attempt > 1 && ($status === 404 || ($status === 409 && $fenced))) {
                return new RetryDecision('done', 'none', 0, $attempt);
            }
            $retryable = self::isJobCommandRetryable($status, $requestSent);
            $unknown = self::isJobCommandOutcomeUnknown($status, $requestSent);
            $unknownNow = $sawUnknown || $unknown;
            $maySend = $command === 'complete' || $fenced || !$unknownNow || $withinCutoff;
            if (($retryable || $unknown) && $maySend) {
                if ($mayRetry) {
                    return $retryNow();
                }

                return self::giveUp($attempt, $unknownNow ? 'outcomeUnknown' : 'exhausted');
            }
            if ($status === 404) {
                return self::giveUp($attempt, 'notFound');
            }
            if ($unknown || ($sawUnknown && $retryable)) {
                return self::giveUp($attempt, 'outcomeUnknown');
            }

            return self::giveUp($attempt, 'terminal');
        }

        if (self::isRetryableStatus($status)) {
            return $mayRetry ? $retryNow() : self::giveUp($attempt, 'exhausted');
        }

        return self::giveUp($attempt, 'terminal');
    }
}
