<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Contract;

use Camunda\Orchestration\Contract\Retry;
use PHPUnit\Framework\TestCase;

final class RetryBudgetTest extends TestCase
{
    public function testUnknownOutcomeRetriesHonourABudgetAbove100(): void
    {
        $d = Retry::step('jobCommand', 100, 504, true, 101, 1, 1);
        self::assertSame('retry', $d->action);
        $d = Retry::step('ordinary', 100, 503, true, 101, 1, 1);
        self::assertSame('retry', $d->action);
        $d = Retry::step('jobCommand', 101, 504, true, 101, 1, 1);
        self::assertSame('giveUp', $d->action);
    }
}
