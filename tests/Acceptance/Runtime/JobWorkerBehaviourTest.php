<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\Api\Model\TenantFilterEnum;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Tests\Support\RecordingGuzzle;
use Camunda\Orchestration\Worker\JobActionClient;
use Camunda\Orchestration\Worker\JobWorker;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour of {@see JobWorker} / {@see JobActionClient} on the paths that are easy to get wrong:
 * handler failures, action failures, shutdown while a job is in flight, and activation
 * backpressure. These pin the worker's current contract; none of them touch a live cluster.
 */
final class JobWorkerBehaviourTest extends TestCase
{
    private RecordingGuzzle $http;

    protected function setUp(): void
    {
        $this->http = new RecordingGuzzle();
    }

    // ------------------------------------------------------------------ dispatch

    public function testEmptyActivationProcessesNothingAndSendsNoFurtherRequests(): void
    {
        $worker = $this->worker([JobFixtures::activation()]);

        $processed = $worker->pollOnce(static function (): never {
            throw new \LogicException('handler must not be called for an empty batch');
        });

        self::assertSame(0, $processed);
        self::assertCount(1, $this->http->requests);
    }

    public function testEveryJobOfABatchIsHandledInOrderAndCompletedWithItsOwnKey(): void
    {
        $worker = $this->worker([
            JobFixtures::activation('101', '102', '103'),
            new Response(204),
            new Response(204),
            new Response(204),
        ]);
        $seen = [];

        $processed = $worker->pollOnce(function (ActivatedJobResult $job, JobActionClient $action) use (&$seen): array {
            $seen[] = [(string) $job->getJobKey(), $job->getType(), $job->getVariables()];

            return ['handled' => (string) $job->getJobKey()];
        });

        self::assertSame(3, $processed);
        self::assertSame([
            ['101', 'greet', ['name' => 'job-101']],
            ['102', 'greet', ['name' => 'job-102']],
            ['103', 'greet', ['name' => 'job-103']],
        ], $seen);
        self::assertCount(4, $this->http->requests);
        foreach (['101', '102', '103'] as $i => $key) {
            $request = $this->http->requests[$i + 1];
            self::assertSame('POST', $request->getMethod());
            self::assertStringEndsWith("/jobs/$key/completion", $request->getUri()->getPath());
            self::assertSame(['variables' => ['handled' => $key]], $this->http->jsonBody($i + 1));
        }
    }

    /**
     * @param array<string, mixed>|null $returned
     */
    #[DataProvider('handlerReturnsWithoutVariables')]
    public function testAutoCompletionWithoutVariablesSendsAnEmptyCompletionBody(?array $returned): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static fn (): ?array => $returned);

        self::assertSame('{}', (string) $this->http->requests[1]->getBody());
    }

    /** @return iterable<string, array{array<string, mixed>|null}> */
    public static function handlerReturnsWithoutVariables(): iterable
    {
        yield 'null' => [null];
        yield 'empty array' => [[]];
    }

    public function testNothingIsCompletedWhenAutoCompleteIsDisabled(): void
    {
        $worker = $this->worker(
            [JobFixtures::activation('7')],
            new JobWorkerOptions(type: 'greet', autoComplete: false),
        );

        $processed = $worker->pollOnce(static fn (): array => ['ignored' => true]);

        self::assertSame(1, $processed);
        self::assertCount(1, $this->http->requests, 'only the activation request must have been sent');
    }

    public function testAnExplicitCompletionIsNotFollowedByAnAutomaticOne(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action): array {
            $action->complete(['explicit' => 1]);
            self::assertTrue($action->wasHandled());

            return ['returned' => 2];
        });

        self::assertCount(2, $this->http->requests);
        self::assertSame(['variables' => ['explicit' => 1]], $this->http->jsonBody(1));
    }

    public function testErrorActionRaisesABpmnErrorAndSuppressesAutoCompletion(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action): array {
            $action->error('PAYMENT_DECLINED', 'card declined', ['reason' => 'limit']);

            return ['mustNotBeCompleted' => true];
        });

        self::assertCount(2, $this->http->requests);
        self::assertStringEndsWith('/jobs/7/error', $this->http->requests[1]->getUri()->getPath());
        self::assertSame(
            ['errorCode' => 'PAYMENT_DECLINED', 'errorMessage' => 'card declined', 'variables' => ['reason' => 'limit']],
            $this->http->jsonBody(1),
        );
    }

    public function testErrorActionOmitsOptionalFieldsWhenNotGiven(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static fn (ActivatedJobResult $job, JobActionClient $action): null => $action->error('E1'));

        self::assertSame(['errorCode' => 'E1'], $this->http->jsonBody(1));
    }

    public function testFailActionDefaultsToNoRetriesAndOmitsOptionalFields(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static fn (ActivatedJobResult $job, JobActionClient $action): null => $action->fail());

        self::assertStringEndsWith('/jobs/7/failure', $this->http->requests[1]->getUri()->getPath());
        self::assertSame(['retries' => 0], $this->http->jsonBody(1));
    }

    public function testFailActionCarriesVariablesRetriesMessageAndBackoff(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static fn (ActivatedJobResult $job, JobActionClient $action): null => $action->fail(
            retries: 4,
            errorMessage: 'downstream timeout',
            retryBackOffMs: 2500,
            variables: ['attempt' => 2],
        ));

        self::assertSame(
            ['retries' => 4, 'errorMessage' => 'downstream timeout', 'retryBackOff' => 2500, 'variables' => ['attempt' => 2]],
            $this->http->jsonBody(1),
        );
    }

    public function testActivationRequestDefaultsAndOmissions(): void
    {
        $worker = $this->worker([JobFixtures::activation()], new JobWorkerOptions(type: 'greet'));

        $worker->pollOnce(static fn (): null => null);

        self::assertSame([
            'type' => 'greet',
            'worker' => 'camunda-orchestration-php',
            'timeout' => 60_000,
            'maxJobsToActivate' => 32,
            'requestTimeout' => 10_000,
            'tenantIds' => ['<default>'],
            'tenantFilter' => 'PROVIDED',
        ], $this->http->jsonBody(0), 'fetchVariable must be omitted and the default tenant sent when not configured');
    }

    public function testOptionsHaveDocumentedDefaults(): void
    {
        $options = new JobWorkerOptions(type: 't');

        self::assertSame(32, $options->maxJobs);
        self::assertSame(60_000, $options->timeoutMs);
        self::assertSame(10_000, $options->requestTimeoutMs);
        self::assertSame([], $options->fetchVariables);
        self::assertTrue($options->autoComplete);
        self::assertSame(250, $options->pollIntervalMs);
        self::assertFalse($options->forked);
        self::assertNull($options->workerName);
        self::assertSame([], $options->tenantIds);
        self::assertSame(TenantFilterEnum::PROVIDED, $options->tenantFilter);
    }

    // ------------------------------------------------------------------ handler failures

    public function testHandlerExceptionFailsTheJobAndTheWorkerCarriesOnWithTheBatch(): void
    {
        $worker = $this->worker([JobFixtures::activation('101', '102'), new Response(204), new Response(204)]);
        $calls = 0;

        $processed = $worker->pollOnce(static function () use (&$calls): never {
            ++$calls;
            throw new \DomainException('handler blew up');
        });

        // Issue #109: a throwing handler fails its job on the broker instead of leaving it
        // to time out, and the remaining jobs of the batch are still dispatched.
        self::assertSame(2, $processed);
        self::assertSame(2, $calls);
        self::assertCount(3, $this->http->requests, 'activation, then one failure per job');
        self::assertStringEndsWith('/jobs/101/failure', $this->http->requests[1]->getUri()->getPath());
        self::assertStringEndsWith('/jobs/102/failure', $this->http->requests[2]->getUri()->getPath());
    }

    public function testHandlerExceptionAfterAnExplicitActionDoesNotCauseASecondAction(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action): never {
            $action->complete();
            throw new \DomainException('late failure');
        });

        self::assertCount(2, $this->http->requests, 'the completion already took the terminal action: no failure on top');
        self::assertStringEndsWith('/jobs/7/completion', $this->http->requests[1]->getUri()->getPath());
    }

    /**
     * @param int $status
     */
    #[DataProvider('rejectedActionStatuses')]
    public function testRejectedJobActionSurfacesAsApiExceptionAndIsNotMarkedHandled(int $status): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), JobFixtures::problem($status, 'REJECTED', 'nope')]);
        $actions = [];

        try {
            $worker->pollOnce(function (ActivatedJobResult $job, JobActionClient $action) use (&$actions): null {
                $actions[] = $action;
                $action->complete(['x' => 1]);

                return null;
            });
            self::fail('Expected an ApiException for the rejected completion.');
        } catch (ApiException $e) {
            self::assertSame($status, $e->getCode());
        }

        self::assertCount(1, $actions);
        self::assertFalse($actions[0]->wasHandled(), 'a rejected action must not count as handled');
        self::assertCount(2, $this->http->requests, 'no automatic retry of the rejected action');
    }

    /** @return iterable<string, array{int}> */
    public static function rejectedActionStatuses(): iterable
    {
        yield '404 job not found' => [404];
        yield '409 job in invalid state' => [409];
        yield '429 rate limited' => [429];
        yield '503 backpressure' => [503];
    }

    public function testRejectedFailAndErrorActionsAlsoSurface(): void
    {
        foreach (['fail', 'error'] as $kind) {
            $this->http = new RecordingGuzzle();
            $worker = $this->worker([JobFixtures::activation('7'), JobFixtures::problem(404, 'NOT_FOUND')]);

            try {
                $worker->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action) use ($kind): null {
                    $kind === 'fail' ? $action->fail(1) : $action->error('E');

                    return null;
                });
                self::fail("Expected an ApiException for the rejected $kind action.");
            } catch (ApiException $e) {
                self::assertSame(404, $e->getCode(), $kind);
            }
        }
    }

    // ------------------------------------------------------------------ run loop / shutdown

    public function testStopRequestedFromAHandlerLetsTheInFlightJobFinishAndEndsTheLoop(): void
    {
        $worker = $this->worker([
            JobFixtures::activation('7', '8'),
            new Response(204),
            new Response(204),
        ], new JobWorkerOptions(type: 'greet', pollIntervalMs: 0));
        $handled = [];

        $worker->run(function (ActivatedJobResult $job, JobActionClient $action) use (&$handled, &$worker): array {
            $handled[] = (string) $job->getJobKey();
            $worker->stop();

            return ['done' => true];
        });

        // stop() is cooperative: the whole in-flight batch is finished and acknowledged, and no
        // further activation is requested (a further poll would exhaust the mock queue and throw).
        self::assertSame(['7', '8'], $handled);
        self::assertCount(3, $this->http->requests);
        self::assertStringEndsWith('/jobs/activation', $this->http->requests[0]->getUri()->getPath());
        self::assertStringEndsWith('/jobs/7/completion', $this->http->requests[1]->getUri()->getPath());
        self::assertStringEndsWith('/jobs/8/completion', $this->http->requests[2]->getUri()->getPath());
    }

    public function testRunKeepsPollingThroughEmptyBatchesUntilAJobArrives(): void
    {
        $worker = $this->worker([
            JobFixtures::activation(),
            JobFixtures::activation(),
            JobFixtures::activation('9'),
            new Response(204),
        ], new JobWorkerOptions(type: 'greet', pollIntervalMs: 0));

        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$worker): null {
            $worker->stop();

            return null;
        });

        self::assertCount(4, $this->http->requests);
    }

    public function testRunAppliesThePollIntervalOnlyAfterAnEmptyBatch(): void
    {
        $worker = $this->worker([
            JobFixtures::activation(),
            JobFixtures::activation('9'),
            new Response(204),
        ], new JobWorkerOptions(type: 'greet', pollIntervalMs: 50));

        $start = microtime(true);
        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$worker): null {
            $worker->stop();

            return null;
        });
        $elapsed = microtime(true) - $start;

        self::assertGreaterThanOrEqual(0.045, $elapsed, 'one empty batch => one poll interval of back-off');
        self::assertLessThan(5.0, $elapsed);
    }

    public function testHandlerFailureInsideRunDoesNotTerminateTheLoop(): void
    {
        $worker = $this->worker([
            JobFixtures::activation('7'),
            new Response(204),
            JobFixtures::activation('8'),
            new Response(204),
        ], new JobWorkerOptions(type: 'greet', pollIntervalMs: 0));
        $calls = 0;

        $worker->run(static function () use (&$calls, &$worker): never {
            if (++$calls === 2) {
                $worker->stop();
            }
            throw new \DomainException('boom');
        });

        self::assertSame(2, $calls, 'a handler exception must not stop the loop from polling again');
        self::assertCount(4, $this->http->requests);
        self::assertStringEndsWith('/jobs/7/failure', $this->http->requests[1]->getUri()->getPath());
        self::assertStringEndsWith('/jobs/8/failure', $this->http->requests[3]->getUri()->getPath());
    }

    // ------------------------------------------------------------------ backpressure

    #[DataProvider('activationFailureStatuses')]
    public function testActivationFailureIsSurvivedWithBackoffAndRepolled(int $status): void
    {
        $sleeps = [];
        $worker = null;
        $worker = new JobWorker(
            $this->http->client([
                JobFixtures::problem($status, 'RESOURCE_EXHAUSTED', 'Broker is under backpressure'),
                JobFixtures::activation('7'),
                new Response(204),
            ]),
            new JobWorkerOptions(type: 'greet', pollIntervalMs: 0),
            null,
            static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
            static fn (): float => 1.0,
        );
        $handled = 0;
        $worker->run(static function () use (&$handled, &$worker): array {
            ++$handled;
            $worker->stop();

            return [];
        });

        self::assertSame(1, $handled);
        self::assertSame([2000], $sleeps);
        self::assertCount(3, $this->http->requests);
    }

    public function testActivationBackoffDoublesWithJitterCapsAndResetsAfterASuccess(): void
    {
        $sleeps = [];
        $queue = [];
        for ($i = 0; $i < 7; ++$i) {
            $queue[] = JobFixtures::problem(503, 'RESOURCE_EXHAUSTED', 'Scripted 503');
        }
        $queue[] = JobFixtures::activation('7');
        $queue[] = new Response(204);
        $queue[] = JobFixtures::problem(503, 'RESOURCE_EXHAUSTED', 'Scripted 503');
        $queue[] = JobFixtures::activation('8');
        $queue[] = new Response(204);
        $worker = null;
        $worker = new JobWorker(
            $this->http->client($queue),
            new JobWorkerOptions(type: 'greet', pollIntervalMs: 0),
            null,
            static function (int $ms) use (&$sleeps): void {
                $sleeps[] = $ms;
            },
            static fn (): float => 1.0,
        );
        $handled = 0;
        $worker->run(static function () use (&$handled, &$worker): array {
            if (++$handled === 2) {
                $worker->stop();
            }

            return [];
        });

        self::assertSame([2000, 4000, 8000, 16000, 32000, 60000, 60000, 2000], $sleeps);
        self::assertSame(2, $handled);
    }

    public function testActivationBackoffUsesEqualJitter(): void
    {
        self::assertSame(1000, JobWorker::activationBackoffMs(1, 0.0));
        self::assertSame(1500, JobWorker::activationBackoffMs(1, 0.5));
        self::assertSame(2000, JobWorker::activationBackoffMs(2, 0.0));
        self::assertSame(30000, JobWorker::activationBackoffMs(20, 0.0));
        self::assertSame(60000, JobWorker::activationBackoffMs(100, 1.0));
    }

    #[DataProvider('nonRetryableActivationStatuses')]
    public function testNonRetryableActivationFailureEndsRun(int $status): void
    {
        $worker = $this->worker(
            [JobFixtures::problem($status, 'DENIED', 'nope')],
            new JobWorkerOptions(type: 'greet', pollIntervalMs: 0),
        );

        try {
            $worker->run(static function (): never {
                throw new \LogicException('no job was activated');
            });
            self::fail('Expected an ApiException.');
        } catch (ApiException $e) {
            self::assertSame($status, $e->getCode());
        }
        self::assertCount(1, $this->http->requests);
    }

    /** @return iterable<string, array{int}> */
    public static function nonRetryableActivationStatuses(): iterable
    {
        yield '400' => [400];
        yield '401' => [401];
        yield '403' => [403];
    }

    public function testA404OnOneJobOfABatchStillDispatchesTheRestOfTheBatch(): void
    {
        $worker = null;
        $worker = new JobWorker(
            $this->http->client([
                JobFixtures::activation('7', '8'),
                JobFixtures::problem(404, 'NOT_FOUND', 'Job not found'),
                new Response(204),
            ]),
            new JobWorkerOptions(type: 'greet', maxJobs: 2, pollIntervalMs: 0),
            null,
            static function (int $ms): void {
            },
        );
        $seen = [];
        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$seen, &$worker): null {
            $key = (string) $job->getJobKey();
            $seen[] = $key;
            if ($key === '8') {
                $worker->stop();
            }
            $action->complete();

            return null;
        });

        self::assertSame(['7', '8'], $seen);
        self::assertCount(3, $this->http->requests);
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
    }

    public function testAWrapped404OnOneJobOfABatchStillDispatchesTheRestOfTheBatch(): void
    {
        $worker = null;
        $worker = new JobWorker(
            $this->http->client([
                JobFixtures::activation('7', '8'),
                JobFixtures::problem(404, 'NOT_FOUND', 'Job not found'),
                new Response(204),
            ]),
            new JobWorkerOptions(type: 'greet', maxJobs: 2, pollIntervalMs: 0),
            null,
            static function (int $ms): void {
            },
        );
        $seen = [];
        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$seen, &$worker): null {
            $key = (string) $job->getJobKey();
            $seen[] = $key;
            if ($key === '8') {
                $worker->stop();
            }
            try {
                $action->complete();
            } catch (\Throwable $e) {
                throw new \RuntimeException('wrapped', 0, $e);
            }

            return null;
        });

        self::assertSame(['7', '8'], $seen);
        self::assertCount(3, $this->http->requests);
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
    }

    /** @return iterable<string, array{bool}> */
    public static function conflictHandlerShapes(): iterable
    {
        yield 'unwrapped' => [false];
        yield 'wrapped in RuntimeException' => [true];
    }

    #[DataProvider('conflictHandlerShapes')]
    public function testA409OnOneJobsCompletionStillCompletesTheRestOfTheBatch(bool $wrap): void
    {
        $worker = null;
        $worker = new JobWorker(
            $this->http->client([
                JobFixtures::activation('7', '8', '9'),
                new Response(204),
                JobFixtures::problem(409, 'INVALID_STATE', 'Job already completed'),
                new Response(204),
            ]),
            new JobWorkerOptions(type: 'greet', maxJobs: 3, pollIntervalMs: 0),
            null,
            static function (int $ms): void {
            },
        );
        $seen = [];
        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$seen, &$worker, $wrap): null {
            $key = (string) $job->getJobKey();
            $seen[] = $key;
            if ($key === '9') {
                $worker->stop();
            }
            try {
                $action->complete();
            } catch (\Throwable $e) {
                if ($wrap) {
                    throw new \RuntimeException('wrapped', 0, $e);
                }

                throw $e;
            }

            return null;
        });

        self::assertSame(['7', '8', '9'], $seen);
        self::assertCount(4, $this->http->requests);
        self::assertSame('/v2/jobs/9/completion', $this->http->requests[3]->getUri()->getPath());
        self::assertSame(1, $worker->jobCommandRejections());
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
    }

    #[DataProvider('settlingCommands')]
    public function testA404OnAJobCommandReleasesTheSlotAndTheWorkerActivatesAgain(string $kind): void
    {
        $worker = null;
        $worker = new JobWorker(
            $this->http->client([
                JobFixtures::activation('7'),
                JobFixtures::problem(404, 'NOT_FOUND', 'Job not found'),
                JobFixtures::activation('8'),
                new Response(204),
            ]),
            new JobWorkerOptions(type: 'greet', maxJobs: 1, pollIntervalMs: 0),
            null,
            static function (int $ms): void {
            },
        );
        $seen = [];
        $worker->run(static function (ActivatedJobResult $job, JobActionClient $action) use (&$seen, &$worker, $kind): null {
            $key = (string) $job->getJobKey();
            $seen[] = $key;
            if ($key === '8') {
                $worker->stop();
                $action->complete();

                return null;
            }
            match ($kind) {
                'complete' => $action->complete(),
                'fail' => $action->fail(1),
                default => $action->error('E'),
            };

            return null;
        });

        self::assertSame(['7', '8'], $seen);
        self::assertCount(4, $this->http->requests);
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
    }

    /** @return iterable<string, array{string}> */
    public static function settlingCommands(): iterable
    {
        yield 'complete' => ['complete'];
        yield 'fail' => ['fail'];
        yield 'throwError' => ['error'];
    }

    /** @return iterable<string, array{int}> */
    public static function activationFailureStatuses(): iterable
    {
        yield '429 too many requests' => [429];
        yield '500 internal error' => [500];
        yield '503 broker backpressure' => [503];
    }

    public function testActivationFailureWithAnUnparsableBodyStillRaisesWithTheHttpStatus(): void
    {
        $worker = $this->worker([new Response(502, [], '<html>bad gateway</html>')]);

        try {
            $worker->pollOnce(static fn (): null => null);
            self::fail('Expected an ApiException.');
        } catch (ApiException $e) {
            self::assertSame(502, $e->getCode());
        }
    }

    public function testRetryAfterHeaderOfABackpressureResponseIsPreservedForTheCaller(): void
    {
        $worker = $this->worker([new Response(
            429,
            ['Content-Type' => 'application/problem+json', 'Retry-After' => '7'],
            '{"title":"TOO_MANY_REQUESTS","status":429}',
        )]);

        try {
            $worker->pollOnce(static fn (): null => null);
            self::fail('Expected an ApiException.');
        } catch (ApiException $e) {
            $headers = array_change_key_case((array) $e->getResponseHeaders(), CASE_LOWER);
            self::assertSame(['7'], $headers['retry-after'] ?? null);
        }
    }

    public function testActivationTransportFailureSurfacesAsApiException(): void
    {
        $worker = $this->worker([new ConnectException('Connection refused', new Request('POST', 'http://localhost:8080/v2/jobs/activation'))]);

        $this->expectException(ApiException::class);

        $worker->pollOnce(static fn (): null => null);
    }

    public function testSuccessfulActivationStatusOtherThan200WithoutJobsIsTreatedAsEmpty(): void
    {
        // The generated client only names 200 as the documented success status; any other 2xx
        // takes its success fallback, which must still be read as an activation result.
        $worker = $this->worker([new Response(201, ['Content-Type' => 'application/json'], '{"jobs":[]}')]);

        self::assertSame(0, $worker->pollOnce(static fn (): null => null));
    }

    public function testJobsActivatedWithASuccessStatusOtherThan200AreStillProcessed(): void
    {
        $activation = JobFixtures::activation('7');
        $worker = $this->worker([
            new Response(201, $activation->getHeaders(), (string) $activation->getBody()),
            new Response(204),
        ]);

        self::assertSame(1, $worker->pollOnce(static fn (): null => null));
        self::assertStringEndsWith('/jobs/7/completion', $this->http->requests[1]->getUri()->getPath());
    }

    /**
     * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $queue
     */
    private function worker(array $queue, ?JobWorkerOptions $options = null): JobWorker
    {
        return $this->http->client($queue)->createJobWorker($options ?? new JobWorkerOptions(type: 'greet'));
    }
}
