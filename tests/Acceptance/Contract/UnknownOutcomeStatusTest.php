<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Contract;

use Camunda\Orchestration\Contract\Retry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 500, 501, 502, 504 and 505+ leave a job command's outcome unknown: a complete is retried
 * within the budget, a fail/throw is not resent once the cutoff has passed.
 */
final class UnknownOutcomeStatusTest extends TestCase
{
    /** @return iterable<string, array{int}> */
    public static function unknownStatuses(): iterable
    {
        foreach ([500, 501, 502, 504, 505, 507, 511, 599] as $s) {
            yield (string) $s => [$s];
        }
    }

    #[DataProvider('unknownStatuses')]
    public function testClassifiedAsOutcomeUnknownNotRetryable(int $status): void
    {
        self::assertTrue(Retry::isJobCommandOutcomeUnknown($status, true));
        self::assertTrue(Retry::isJobCommandOutcomeUnknown($status, false));
        self::assertFalse(Retry::isJobCommandRetryable($status, true));
    }

    #[DataProvider('unknownStatuses')]
    public function testCompleteRetriesBoundedByBudget(int $status): void
    {
        $d = Retry::step('jobCommand', 1, $status, true, 3, 10, 100, 'complete');
        self::assertSame('retry', $d->action);
        self::assertSame(2, $d->nextAttempt);
        $d = Retry::step('jobCommand', 3, $status, true, 3, 10, 100, 'complete');
        self::assertSame('giveUp', $d->action);
        self::assertSame('outcomeUnknown', $d->reason);
    }

    #[DataProvider('unknownStatuses')]
    public function testFailAndThrowAreNotResentPastTheCutoff(int $status): void
    {
        foreach (['fail', 'throw'] as $command) {
            $d = Retry::step('jobCommand', 1, $status, true, 5, 10, 100, $command, false, false, false);
            self::assertSame('giveUp', $d->action, $command);
            self::assertSame('outcomeUnknown', $d->reason, $command);
            $d = Retry::step('jobCommand', 1, $status, true, 5, 10, 100, $command, false, false, true);
            self::assertSame('retry', $d->action, $command);
        }
    }
}
