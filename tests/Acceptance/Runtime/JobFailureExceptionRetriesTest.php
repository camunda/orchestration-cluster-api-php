<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Worker\JobFailureException;
use PHPUnit\Framework\TestCase;

final class JobFailureExceptionRetriesTest extends TestCase
{
    public function testExplicitNegativeRetriesAreSentAsGiven(): void
    {
        self::assertSame(-1, (new JobFailureException('x', -1))->toRequest(3)->getRetries());
    }

    public function testExplicitZeroAndPositiveRetriesAreSentAsGiven(): void
    {
        self::assertSame(0, (new JobFailureException('x', 0))->toRequest(3)->getRetries());
        self::assertSame(7, (new JobFailureException('x', 7))->toRequest(3)->getRetries());
    }

    public function testNullRetriesDecrementCurrentFlooredAtZero(): void
    {
        self::assertSame(2, (new JobFailureException('x'))->toRequest(3)->getRetries());
        self::assertSame(0, (new JobFailureException('x'))->toRequest(0)->getRetries());
    }
}
