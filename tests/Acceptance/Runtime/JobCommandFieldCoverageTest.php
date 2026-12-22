<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\Api\Model\JobCompletionRequest;
use Camunda\Orchestration\Api\Model\JobErrorRequest;
use Camunda\Orchestration\Api\Model\JobFailRequest;
use Camunda\Orchestration\Api\Model\JobResultUserTask;
use Camunda\Orchestration\Semantic\BusinessId;
use Camunda\Orchestration\Semantic\JobLeaseToken;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Tests\Support\RecordingGuzzle;
use Camunda\Orchestration\Worker\JobActionClient;
use Camunda\Orchestration\Worker\JobBpmnErrorException;
use Camunda\Orchestration\Worker\JobFailureException;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Issue #233: every hand-written job surface (fail, BPMN error, complete; in exception /
 * return-value form and in helper form) must send every property of the matching spec
 * request schema. The property list comes from the bundled spec, so a property added to
 * the spec later fails this test until the surfaces support it. `jobLeaseToken` is owned
 * by the runtime and checked to be injected from the activated job.
 *
 * Both worker transports (polling and forked) run handlers through the same dispatch, so
 * the polling worker covers them; forked children's requests are not observable here.
 */
final class JobCommandFieldCoverageTest extends TestCase
{
    private const LEASE_TOKEN = 'lease-token-1';

    /** Wire values used for each property. */
    private const WIRE = [
        'variables' => ['order' => 42],
        'retries' => 2,
        'errorMessage' => 'card declined',
        'retryBackOff' => 1500,
        'errorCode' => 'PAYMENT_DECLINED',
        'businessId' => 'order-42',
        'result' => ['denied' => true, 'deniedReason' => 'no', 'type' => 'userTask'],
    ];

    /**
     * @param string $schema The spec request schema the surface must cover.
     * @param string $pathSuffix The endpoint the surface must call.
     * @param \Closure(ActivatedJobResult, JobActionClient): (JobCompletionRequest|null|void) $handler
     */
    #[DataProvider('surfaces')]
    public function testSurfaceSendsEverySpecProperty(string $schema, string $pathSuffix, \Closure $handler): void
    {
        $properties = self::specProperties($schema);
        foreach ($properties as $property) {
            if ($property !== 'jobLeaseToken') {
                self::assertArrayHasKey($property, self::WIRE, "$schema.$property is new in the spec: support it on the job surfaces and add it here");
            }
        }

        $http = new RecordingGuzzle();
        $worker = $http->client([self::leasedActivation('7'), new Response(204)])
            ->createJobWorker(new JobWorkerOptions(type: 'greet'));
        $worker->pollOnce($handler);

        self::assertCount(2, $http->requests);
        self::assertStringEndsWith("/jobs/7/$pathSuffix", $http->requests[1]->getUri()->getPath());
        $body = $http->jsonBody(1);
        $expected = [];
        foreach ($properties as $property) {
            $expected[$property] = $property === 'jobLeaseToken' ? self::LEASE_TOKEN : self::WIRE[$property];
        }
        ksort($expected);
        ksort($body);
        self::assertSame($expected, $body);
    }

    /** @return iterable<string, array{string, string, \Closure(ActivatedJobResult, JobActionClient): (JobCompletionRequest|null|void)}> */
    public static function surfaces(): iterable
    {
        $w = self::WIRE;
        yield 'fail helper' => ['JobFailRequest', 'failure', static function (ActivatedJobResult $job, JobActionClient $a) use ($w): void {
            $a->fail($w['retries'], $w['errorMessage'], $w['retryBackOff'], $w['variables']);
        }];
        yield 'fail exception' => ['JobFailRequest', 'failure', static function () use ($w): never {
            throw new JobFailureException($w['errorMessage'], $w['retries'], $w['retryBackOff'], $w['variables']);
        }];
        yield 'error helper' => ['JobErrorRequest', 'error', static function (ActivatedJobResult $job, JobActionClient $a) use ($w): void {
            $a->error($w['errorCode'], $w['errorMessage'], $w['variables']);
        }];
        yield 'error exception' => ['JobErrorRequest', 'error', static function () use ($w): never {
            throw new JobBpmnErrorException($w['errorCode'], $w['errorMessage'], $w['variables']);
        }];
        yield 'complete helper' => ['JobCompletionRequest', 'completion', static function (ActivatedJobResult $job, JobActionClient $a) use ($w): void {
            $a->complete($w['variables'], self::userTaskResult(), $w['businessId']);
        }];
        yield 'complete return value' => ['JobCompletionRequest', 'completion', static function () use ($w): JobCompletionRequest {
            return (new JobCompletionRequest())
                ->setVariables($w['variables'])
                ->setResult(self::userTaskResult())
                ->setBusinessId(new BusinessId($w['businessId']));
        }];
    }

    public function testFailureExceptionDefaultsToRetriesMinusOne(): void
    {
        $http = new RecordingGuzzle();
        $worker = $http->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker(new JobWorkerOptions(type: 'greet'));
        $worker->pollOnce(static function (): never {
            throw new JobFailureException('boom');
        });

        self::assertSame(['retries' => 2, 'errorMessage' => 'boom'], $http->jsonBody(1));
    }

    /**
     * A caller-supplied lease token must not reach the wire for an unleased job: the
     * command would be fenced while the runtime treats it as unfenced.
     *
     * @param \Closure(ActivatedJobResult, JobActionClient): (JobCompletionRequest|null|void) $handler
     */
    #[DataProvider('staleTokenSurfaces')]
    public function testUnleasedJobDropsCallerLeaseToken(\Closure $handler): void
    {
        $http = new RecordingGuzzle();
        $worker = $http->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker(new JobWorkerOptions(type: 'greet'));
        $worker->pollOnce($handler);

        self::assertCount(2, $http->requests);
        $body = $http->jsonBody(1);
        self::assertArrayNotHasKey('jobLeaseToken', $body);
        self::assertNotSame([], $body);
    }

    /** @return iterable<string, array{\Closure(ActivatedJobResult, JobActionClient): (JobCompletionRequest|null|void)}> */
    public static function staleTokenSurfaces(): iterable
    {
        $stale = new JobLeaseToken('stale');
        yield 'completeWith' => [static function (ActivatedJobResult $job, JobActionClient $a) use ($stale): void {
            $a->completeWith((new JobCompletionRequest())->setVariables(['a' => 1])->setJobLeaseToken($stale));
        }];
        yield 'complete return value' => [static function () use ($stale): JobCompletionRequest {
            return (new JobCompletionRequest())->setVariables(['a' => 1])->setJobLeaseToken($stale);
        }];
        yield 'failWith' => [static function (ActivatedJobResult $job, JobActionClient $a) use ($stale): void {
            $a->failWith((new JobFailRequest())->setRetries(1)->setJobLeaseToken($stale));
        }];
        yield 'errorWith' => [static function (ActivatedJobResult $job, JobActionClient $a) use ($stale): void {
            $a->errorWith((new JobErrorRequest())->setErrorCode('E')->setJobLeaseToken($stale));
        }];
        // Constructor-null optional fields must not be routed through throwing setters.
        yield 'complete return value, constructor nulls' => [static function (): JobCompletionRequest {
            return new JobCompletionRequest(['variables' => ['a' => 1], 'result' => null, 'jobLeaseToken' => null]);
        }];
        yield 'completeWith, constructor nulls' => [static function (ActivatedJobResult $job, JobActionClient $a): void {
            $a->completeWith(new JobCompletionRequest(['result' => null, 'variables' => null, 'jobLeaseToken' => null]));
        }];
        yield 'failWith, constructor nulls' => [static function (ActivatedJobResult $job, JobActionClient $a) use ($stale): void {
            $a->failWith(new JobFailRequest(['retries' => 1, 'errorMessage' => null, 'variables' => null, 'jobLeaseToken' => $stale]));
        }];
    }

    /** Invalid UTF-8 in a typed exception message must not abort the batch. */
    public function testTypedExceptionMessagesAreUtf8Normalised(): void
    {
        foreach ([new JobFailureException("payload \xB1", 1), new JobBpmnErrorException('E', "payload \xB1")] as $exception) {
            $http = new RecordingGuzzle();
            $worker = $http->client([JobFixtures::activation('7'), new Response(204)])
                ->createJobWorker(new JobWorkerOptions(type: 'greet'));
            $worker->pollOnce(static function () use ($exception): never {
                throw $exception;
            });
            self::assertCount(2, $http->requests);
            $message = $http->jsonBody(1)['errorMessage'] ?? null;
            self::assertIsString($message);
            self::assertTrue(mb_check_encoding($message, 'UTF-8'));
        }
    }

    /** Unencodable variables in a typed exception fall back to a minimal failure and keep the batch going. */
    public function testTypedExceptionWithUnencodableVariablesFallsBackToFailure(): void
    {
        foreach ([new JobFailureException('boom', 1, 0, ['v' => INF]), new JobBpmnErrorException('E', 'boom', ['v' => INF])] as $exception) {
            $http = new RecordingGuzzle();
            $worker = $http->client([JobFixtures::activation('7'), new Response(204)])
                ->createJobWorker(new JobWorkerOptions(type: 'greet'));
            $worker->pollOnce(static function () use ($exception): never {
                throw $exception;
            });
            self::assertCount(2, $http->requests);
            self::assertStringEndsWith('/failure', $http->requests[1]->getUri()->getPath());
            $body = $http->jsonBody(1);
            self::assertSame(2, $body['retries'] ?? null);
            self::assertArrayNotHasKey('variables', $body);
        }
    }

    private static function userTaskResult(): JobResultUserTask
    {
        return (new JobResultUserTask())->setType('userTask')->setDenied(true)->setDeniedReason('no');
    }

    /** @return list<string> */
    private static function specProperties(string $schema): array
    {
        $spec = json_decode((string) file_get_contents(__DIR__ . '/../../../external-spec/bundled/rest-api.bundle.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($spec);
        /** @var array{components: array{schemas: array<string, array{properties: array<string, mixed>}>}} $spec */
        $properties = array_keys($spec['components']['schemas'][$schema]['properties']);
        sort($properties);

        return $properties;
    }

    private static function leasedActivation(string $jobKey): Response
    {
        $job = JobFixtures::job($jobKey);
        $job['jobLeaseToken'] = self::LEASE_TOKEN;

        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['jobs' => [$job]]));
    }
}
