<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance;

use Camunda\Orchestration\Api\Model\JobTypeStatisticsFilter;
use Camunda\Orchestration\Api\ObjectSerializer;
use PHPUnit\Framework\TestCase;

/**
 * date-time values keep millisecond precision on the wire (issue #235):
 * DateTimeInterface::ATOM silently truncated them to whole seconds.
 */
final class DateTimeSerializationTest extends TestCase
{
    public function testRequestBodyDateTimeKeepsMilliseconds(): void
    {
        $filter = new JobTypeStatisticsFilter([
            'from' => new \DateTime('2024-07-28T15:51:28.071Z'),
            'to' => new \DateTime('2024-07-29T15:51:28.071Z'),
        ]);

        $json = json_encode(ObjectSerializer::sanitizeForSerialization($filter));

        self::assertIsString($json);
        self::assertStringContainsString('"from":"2024-07-28T15:51:28.071+00:00"', $json);
        self::assertStringContainsString('"to":"2024-07-29T15:51:28.071+00:00"', $json);
    }

    public function testQueryStringDateTimeKeepsMilliseconds(): void
    {
        self::assertSame(
            '2024-07-28T15:51:28.071+00:00',
            ObjectSerializer::toString(new \DateTime('2024-07-28T15:51:28.071Z')),
        );
    }
}
