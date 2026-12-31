<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\Model\TenantFilterEnum;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Tests\Support\RecordingGuzzle;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use PHPUnit\Framework\TestCase;

/**
 * Issue #328: the job worker must be able to send every property of the spec's
 * `activateJobs` request. The property list comes from the bundled spec, so a property
 * added to the spec later fails this test until {@see JobWorkerOptions} supports it.
 */
final class JobActivationFieldCoverageTest extends TestCase
{
    public function testWorkerOptionsReachEverySpecProperty(): void
    {
        $http = new RecordingGuzzle();
        // Every value differs from its default, so a hard-coded one cannot pass.
        $http->client([JobFixtures::activation()])->createJobWorker(new JobWorkerOptions(
            type: 'greet',
            maxJobs: 3,
            timeoutMs: 1234,
            requestTimeoutMs: 567,
            fetchVariables: ['order'],
            workerName: 'worker-1',
            tenantIds: ['acme'],
            withLease: true,
            tenantFilter: TenantFilterEnum::ASSIGNED,
        ))->pollOnce(static fn (): null => null);

        $body = $http->jsonBody(0);
        ksort($body);
        self::assertSame([
            'fetchVariable' => ['order'],
            'maxJobsToActivate' => 3,
            'requestTimeout' => 567,
            'tenantFilter' => 'ASSIGNED',
            'tenantIds' => ['acme'],
            'timeout' => 1234,
            'type' => 'greet',
            'withLease' => true,
            'worker' => 'worker-1',
        ], $body);
        self::assertSame(
            self::specProperties(),
            array_keys($body),
            'JobActivationRequest changed in the spec: support the property in JobWorkerOptions and add it here',
        );
    }

    /** @return list<string> */
    private static function specProperties(): array
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../../../external-spec/bundled/rest-api.bundle.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        /** @var array{components: array{schemas: array<string, array{properties: array<string, mixed>}>}} $spec */
        $properties = array_keys($spec['components']['schemas']['JobActivationRequest']['properties']);
        sort($properties);

        return $properties;
    }
}
