<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\CamundaClient;
use Camunda\Orchestration\Config\ConfigResolver;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Worker\JobActionClient;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;

/**
 * Issue #193 (stable/10 backport): the worker sends no follow-up `failJob` when a job
 * command's outcome is unknown, and logs a 404 as job not found. stable/10 has no HTTP
 * retry middleware, so the retry-classification tests from main do not apply here.
 */
final class JobCommandOutcomeTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var list<string> */
    private array $warnings = [];

    /** @var list<string> */
    private array $debugs = [];

    /** @return iterable<string, array{int}> */
    public static function unknownOutcomeStatuses(): iterable
    {
        yield '504 gateway timeout' => [504];
        yield '502 bad gateway' => [502];
        yield '500 server error' => [500];
    }

    #[DataProvider('unknownOutcomeStatuses')]
    public function testUnknownOutcomeOnAutoCompletionIsSentOnceWithNoFailJob(int $status): void
    {
        $processed = $this->client([
            JobFixtures::activation('7', '8'),
            JobFixtures::problem($status, 'RESOURCE_EXHAUSTED', 'outcome unknown'),
            new Response(204),
        ])->createJobWorker($this->options())->pollOnce(static fn (): array => ['ok' => true]);

        self::assertSame(2, $processed, 'the dispatch loop carries on with the batch');
        self::assertSame(
            ['/jobs/activation', '/jobs/7/completion', '/jobs/8/completion'],
            $this->paths(),
            'exactly one completion request for job 7 and no failJob',
        );
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('Job 7: job command outcome unknown (HTTP ' . $status . ')', $this->warnings[0]);
        self::assertStringContainsString('may have completed', $this->warnings[0]);
    }

    public function testReadTimeoutOnCompletionIsNotRetriedAndNotFailed(): void
    {
        $timeout = static fn (RequestInterface $request): ConnectException => new ConnectException(
            'cURL error 28: Operation timed out',
            $request,
            null,
            ['errno' => 28],
        );
        $this->client([JobFixtures::activation('7'), $timeout])
            ->createJobWorker($this->options())
            ->pollOnce(static fn (): array => []);

        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths());
        self::assertStringContainsString('outcome unknown (no response)', $this->warnings[0]);
    }

    public function testUnknownOutcomeOfAnExplicitActionDoesNotFailTheJob(): void
    {
        $this->client([JobFixtures::activation('7'), JobFixtures::problem(504, 'GATEWAY_TIMEOUT')])
            ->createJobWorker($this->options())
            ->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action): null {
                $action->complete();

                return null;
            });

        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths());
        self::assertCount(1, $this->warnings);
    }

    public function testWrappedUnknownOutcomeOfAnExplicitActionDoesNotAbortTheBatch(): void
    {
        foreach (['complete', 'fail', 'error'] as $method) {
            $this->requests = [];
            $this->warnings = [];
<<<<<<< HEAD
            $this->client([JobFixtures::activation('7'), JobFixtures::problem(504, 'GATEWAY_TIMEOUT')])
=======
            $this->debugs = [];
            $this->client([JobFixtures::activation('7'), ...array_fill(0, $sent, JobFixtures::problem(504, 'GATEWAY_TIMEOUT'))])
>>>>>>> f98ef5f (feat(worker): skip automatic complete/failJob after a handler's terminal command (#205))
                ->createJobWorker($this->options())
                ->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action) use ($method): never {
                    try {
                        match ($method) {
                            'complete' => $action->complete(),
                            'fail' => $action->fail(1, 'x'),
                            default => $action->error('E'),
                        };
                    } catch (ApiException $e) {
                        throw new \RuntimeException('wrapped', 0);
                    }
                    throw new \LogicException('unreachable');
                });

            self::assertCount(2, $this->paths(), $method);
            self::assertCount(1, $this->warnings, $method);
            self::assertStringContainsString('skipping automatic failJob', implode("\n", $this->debugs), $method);
        }
    }

    public function testCaught404OfAnExplicitActionWarnsJobNotFoundAndIsNotAutoCompleted(): void
    {
        foreach (['complete', 'fail', 'error'] as $method) {
            $this->requests = [];
            $this->warnings = [];
            $this->debugs = [];
            $this->client([JobFixtures::activation('7'), JobFixtures::problem(404, 'NOT_FOUND')])
                ->createJobWorker($this->options())
                ->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action) use ($method): null {
                    try {
                        match ($method) {
                            'complete' => $action->complete(),
                            'fail' => $action->fail(1, 'x'),
                            default => $action->error('E'),
                        };
                    } catch (ApiException) {
                    }

                    return null;
                });

            self::assertCount(2, $this->paths(), $method);
            self::assertCount(1, $this->warnings, $method);
            self::assertStringContainsString('job not found', implode("\n", $this->warnings), $method);
            self::assertStringContainsString('skipping automatic complete', implode("\n", $this->debugs), $method);
        }
    }

    public function testCaughtUnknownOutcomeOfAnExplicitActionIsNotAutoCompleted(): void
    {
        foreach (['complete', 'error'] as $method) {
            $this->requests = [];
            $this->warnings = [];
<<<<<<< HEAD
            $this->client([JobFixtures::activation('7'), JobFixtures::problem(504, 'GATEWAY_TIMEOUT')])
=======
            $this->debugs = [];
            $sent = $method === 'complete' ? 3 : 1;
            $this->client([JobFixtures::activation('7'), ...array_fill(0, $sent, JobFixtures::problem(504, 'GATEWAY_TIMEOUT'))])
>>>>>>> f98ef5f (feat(worker): skip automatic complete/failJob after a handler's terminal command (#205))
                ->createJobWorker($this->options())
                ->pollOnce(static function (ActivatedJobResult $job, JobActionClient $action) use ($method): null {
                    try {
                        $method === 'complete' ? $action->complete() : $action->error('E');
                    } catch (ApiException) {
                    }

                    return null;
                });

            $path = $method === 'complete' ? '/jobs/7/completion' : '/jobs/7/error';
            self::assertSame(['/jobs/activation', $path], $this->paths(), $method);
            self::assertCount(1, $this->warnings, $method);
            self::assertStringContainsString('not auto-completing', implode("\n", $this->warnings));
            self::assertStringContainsString('skipping automatic complete', implode("\n", $this->debugs), $method);
        }
    }

    public function testUnknownOutcomeOfTheWorkersOwnFailJobIsNotRepeated(): void
    {
        $this->client([JobFixtures::activation('7'), JobFixtures::problem(504, 'GATEWAY_TIMEOUT')])
            ->createJobWorker($this->options())
            ->pollOnce(static function (): never {
                throw new \RuntimeException('boom');
            });

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths());
        self::assertCount(1, $this->warnings);
    }

    /** @return iterable<string, array{int, string}> */
    public static function preSendFailures(): iterable
    {
        yield 'dns' => [6, 'cURL error 6: Could not resolve host: camunda'];
        yield 'refused' => [7, 'cURL error 7: Failed to connect to camunda port 8080: Connection refused'];
        yield 'tls handshake' => [35, 'cURL error 35: OpenSSL SSL_connect: SSL_ERROR_SYSCALL'];
        yield 'connect timeout' => [28, 'cURL error 28: Connection timed out after 5001 milliseconds'];
    }

    /** A connection that failed before send was not applied: it surfaces, no failJob, no warning. */
    #[DataProvider('preSendFailures')]
    public function testPreSendTransportFailureOnCompletionSurfaces(int $errno, string $message): void
    {
        $failure = static fn (RequestInterface $request): ConnectException => new ConnectException(
            $message,
            $request,
            null,
            ['errno' => $errno],
        );
        $worker = $this->client([JobFixtures::activation('7'), $failure])
            ->createJobWorker($this->options());

        try {
            $worker->pollOnce(static fn (): array => []);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(0, $e->getCode());
        }
        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'no retry, no failJob');
        self::assertSame([], $this->warnings);
    }

    /** @return iterable<string, array{int, string}> */
    public static function notAppliedStatuses(): iterable
    {
        yield '503 without RESOURCE_EXHAUSTED' => [503, 'SERVICE_UNAVAILABLE'];
        yield '429' => [429, 'TOO_MANY_REQUESTS'];
    }

    /**
     * stable/10 has no HTTP retry middleware, so a not-applied rejection (429/503) is
     * not retried here; it is not an unknown outcome either, so it keeps surfacing.
     */
    #[DataProvider('notAppliedStatuses')]
    public function testNotAppliedCompletionStillSurfaces(int $status, string $title): void
    {
        $worker = $this->client([
            JobFixtures::activation('7'),
            JobFixtures::problem($status, $title),
        ])->createJobWorker($this->options());

        try {
            $worker->pollOnce(static fn (): array => []);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame($status, $e->getCode());
        }
        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'no follow-up failJob');
        self::assertSame([], $this->warnings);
    }

    public function testNotFoundIsLoggedWithoutStackTraceAndStillSurfaces(): void
    {
        $worker = $this->client([JobFixtures::activation('7'), JobFixtures::problem(404, 'NOT_FOUND')])
            ->createJobWorker($this->options());

        try {
            $worker->pollOnce(static fn (): array => []);
            self::fail('Expected ApiException');
        } catch (ApiException $e) {
            self::assertSame(404, $e->getCode());
        }
        self::assertSame(['Job 7: job not found (already completed, failed or timed out)'], $this->warnings);
        self::assertCount(2, $this->requests);
    }

<<<<<<< HEAD
=======
    public function testMiddlewareRetriesJobCommandOnlyOnPreSendConnectionFailure(): void
    {
        $request = new Request('POST', 'http://localhost/v2/jobs/7/completion', [], '{}');
        foreach ([7 => 2, 6 => 2, 35 => 2, 28 => 1, 56 => 1] as $errno => $expected) {
            $calls = 0;
            $handler = static function (RequestInterface $r) use (&$calls, $errno): \GuzzleHttp\Promise\PromiseInterface {
                ++$calls;

                return $calls === 1
                    ? \GuzzleHttp\Promise\Create::rejectionFor(new ConnectException('x', $r, null, ['errno' => $errno]))
                    : \GuzzleHttp\Promise\Create::promiseFor(new Response(204));
            };
            $middleware = new RetryMiddleware(3, 0, 0, static fn (): float => 0.0);
            try {
                $middleware($handler)($request, [])->wait();
            } catch (ConnectException) {
            }
            self::assertSame($expected, $calls, "curl errno $errno");
        }
    }

    public function testMiddlewareRetriesJobCommandOnResponselessRequestExceptionPreSendFailure(): void
    {
        $request = new Request('POST', 'http://localhost/v2/jobs/7/completion', [], '{}');
        foreach ([5 => 2, 6 => 2, 28 => 1] as $errno => $expected) {
            $calls = 0;
            $handler = static function (RequestInterface $r) use (&$calls, $errno): \GuzzleHttp\Promise\PromiseInterface {
                ++$calls;

                return $calls === 1
                    ? \GuzzleHttp\Promise\Create::rejectionFor(new RequestException('x', $r, null, null, ['errno' => $errno]))
                    : \GuzzleHttp\Promise\Create::promiseFor(new Response(204));
            };
            $middleware = new RetryMiddleware(3, 0, 0, static fn (): float => 0.0);
            try {
                $middleware($handler)($request, [])->wait();
            } catch (RequestException) {
            }
            self::assertSame($expected, $calls, "curl errno $errno");
        }
    }

    public function testMiddlewareRecognisesJobCommands(): void
    {
        self::assertTrue(RetryMiddleware::isJobCommand(new Request('POST', '/v2/jobs/1/completion')));
        self::assertTrue(RetryMiddleware::isJobCommand(new Request('POST', '/v2/jobs/1/failure')));
        self::assertTrue(RetryMiddleware::isJobCommand(new Request('POST', '/v2/jobs/1/error')));
        self::assertFalse(RetryMiddleware::isJobCommand(new Request('POST', '/v2/jobs/activation')));
        self::assertFalse(RetryMiddleware::isJobCommand(new Request('PATCH', '/v2/jobs/1')));
        self::assertFalse(RetryMiddleware::isJobCommand(new Request('POST', '/v2/user-tasks/1/completion')));
    }

    public function testHandlerCompletingViaTheClientDirectlyIsNotAutoCompleted(): void
    {
        $processed = $this->client([
            JobFixtures::activation('7'),
            new Response(204),
        ])->createJobWorker($this->options())->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): array {
                $action->client()->completeJob((string) $job->getJobKey());

                return ['ignored' => true];
            },
        );

        self::assertSame(1, $processed);
        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'exactly one terminal command');
    }

    public function testHandlerThrowingAfterADirectCompletionGetsNoFailJob(): void
    {
        $this->client([
            JobFixtures::activation('7'),
            new Response(204),
        ])->createJobWorker($this->options())->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): void {
                $action->client()->completeJob((string) $job->getJobKey());

                throw new \RuntimeException('after completing');
            },
        );

        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'exactly one terminal command');
        self::assertCount(1, $this->warnings);
        self::assertStringContainsString('Job 7: handler threw after sending a job command', $this->warnings[0]);
        self::assertStringContainsString('Job 7: handler threw after sending a terminal command; skipping automatic failJob', implode("\n", $this->debugs));
    }

    public function testHandlerThrowingAfterADirectCompletionWithUnknownOutcomeGetsNoFailJob(): void
    {
        $this->client([
            JobFixtures::activation('7'),
            JobFixtures::problem(504, 'GATEWAY_TIMEOUT', 'outcome unknown'),
        ])->createJobWorker($this->options())->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): void {
                $action->client()->completeJob((string) $job->getJobKey());
            },
        );

        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'exactly one terminal command');
    }

    public function testNestedDispatchKeepsTheOuterJobsCommandRecord(): void
    {
        $client = $this->client([
            JobFixtures::activation('7'),
            new Response(204),
            JobFixtures::activation('8'),
            new Response(204),
        ]);
        $outer = $client->createJobWorker($this->options());
        $inner = $client->createJobWorker($this->options());
        $outer->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action) use ($inner): void {
                $action->client()->completeJob((string) $job->getJobKey());
                $inner->pollOnce(static fn (): array => []);
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/7/completion', '/jobs/activation', '/jobs/8/completion'],
            $this->paths(),
            'exactly one terminal command per job',
        );
    }

    public function testNestedDispatchThenOuterThrowGetsNoFailJob(): void
    {
        $client = $this->client([
            JobFixtures::activation('7'),
            new Response(204),
            JobFixtures::activation('8'),
            new Response(204),
        ]);
        $outer = $client->createJobWorker($this->options());
        $inner = $client->createJobWorker($this->options());
        $outer->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action) use ($inner): void {
                $action->complete();
                $inner->pollOnce(static fn (): array => []);

                throw new \RuntimeException('after the nested dispatch');
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/7/completion', '/jobs/activation', '/jobs/8/completion'],
            $this->paths(),
            'exactly one terminal command per job',
        );
    }

    public function testNestedReactivationOfTheSameJobIsAutoCompleted(): void
    {
        $client = $this->client([
            JobFixtures::activation('7'),
            new Response(204),
            JobFixtures::activation('7'),
            new Response(204),
        ]);
        $outer = $client->createJobWorker($this->options());
        $inner = $client->createJobWorker($this->options());
        $outer->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action) use ($inner): void {
                $action->fail(1, 'retry later');
                $inner->pollOnce(static fn (): array => []);
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/7/failure', '/jobs/activation', '/jobs/7/completion'],
            $this->paths(),
            'the inner activation gets its own record and is auto-completed',
        );
    }

    public function testNestedReactivationOfTheSameJobGetsFailJobWhenItsHandlerThrows(): void
    {
        $client = $this->client([
            JobFixtures::activation('7'),
            new Response(204),
            JobFixtures::activation('7'),
            new Response(204),
        ]);
        $outer = $client->createJobWorker($this->options());
        $inner = $client->createJobWorker($this->options());
        $outer->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action) use ($inner): void {
                $action->fail(1, 'retry later');
                $inner->pollOnce(static function (): never {
                    throw new \RuntimeException('inner handler failed');
                });
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/7/failure', '/jobs/activation', '/jobs/7/failure'],
            $this->paths(),
            'the inner activation\'s handler failure is reported',
        );
    }

    public function testHandlerFailingThenReturningSendsOnlyTheFail(): void
    {
        $this->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker($this->options())->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action): array {
                    $action->fail(retries: 0, errorMessage: 'nope');

                    return ['ignored' => true];
                },
            );

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths(), 'exactly one terminal command');
        self::assertSame([], $this->warnings);
        self::assertStringContainsString('Job 7: handler already sent a terminal command; skipping automatic complete', implode("\n", $this->debugs));
    }

    public function testHandlerThrowingErrorThenReturningSendsOnlyTheError(): void
    {
        $this->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker($this->options())->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action): array {
                    $action->error('BUSINESS', 'bpmn error');

                    return ['ignored' => true];
                },
            );

        self::assertSame(['/jobs/activation', '/jobs/7/error'], $this->paths(), 'exactly one terminal command');
        self::assertStringContainsString('skipping automatic complete', implode("\n", $this->debugs));
    }

    public function testHandlerCompletingThenReturningSendsExactlyOneComplete(): void
    {
        $this->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker($this->options())->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action): array {
                    $action->complete(['done' => true]);

                    return ['ignored' => true];
                },
            );

        self::assertSame(['/jobs/activation', '/jobs/7/completion'], $this->paths(), 'exactly one terminal command');
        self::assertStringContainsString('skipping automatic complete', implode("\n", $this->debugs));
    }

    public function testHandlerFailingThenThrowingGetsNoFailJobAfterTheFail(): void
    {
        $this->client([JobFixtures::activation('7'), new Response(204)])
            ->createJobWorker($this->options())->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action): void {
                    $action->fail(retries: 2, errorMessage: 'nope');

                    throw new \RuntimeException('after failing');
                },
            );

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths(), 'exactly one terminal command');
        self::assertStringContainsString('Job 7: handler threw after sending a terminal command; skipping automatic failJob', implode("\n", $this->debugs));
    }

>>>>>>> f98ef5f (feat(worker): skip automatic complete/failJob after a handler's terminal command (#205))
    private function options(): JobWorkerOptions
    {
        $record = function (string $message, bool $debug): void {
            if ($debug) {
                $this->debugs[] = $message;
            } else {
                $this->warnings[] = $message;
            }
        };
        $logger = new class ($record) extends AbstractLogger {
            /** @param \Closure(string, bool): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)((string) $message, $level === LogLevel::DEBUG);
            }
        };

        return new JobWorkerOptions(type: 'greet', logger: $logger);
    }

    /**
     * @param list<Response|\Closure(RequestInterface): \Throwable> $queue
     */
    private function client(array $queue): CamundaClient
    {
        $mock = new MockHandler(array_map(
            static fn (Response|\Closure $item) => $item instanceof \Closure
                ? static fn (RequestInterface $request) => \GuzzleHttp\Promise\Create::rejectionFor($item($request))
                : $item,
            $queue,
        ));
        $stack = HandlerStack::create($mock);
        $stack->push(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $this->requests[] = $request;

                return $handler($request, $options);
            };
        });

        return CamundaClient::fromConfiguration(
            ConfigResolver::resolve(overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE'], environment: []),
            new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
        );
    }

    /** @return list<string> */
    private function paths(): array
    {
        return array_map(
            static fn (RequestInterface $r): string => (string) preg_replace('#^.*?(/jobs/)#', '$1', $r->getUri()->getPath()),
            $this->requests,
        );
    }
}
