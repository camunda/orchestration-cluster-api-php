<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\Api\ObjectSerializer;
use Camunda\Orchestration\CamundaClient;
use Camunda\Orchestration\Config\ConfigResolver;
use Camunda\Orchestration\Config\UnfencedFailAndError;
use Camunda\Orchestration\Exception\ConfigurationException;
use Camunda\Orchestration\Http\RetryMiddleware;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Worker\JobActionClient;
use Camunda\Orchestration\Worker\JobCommandRetryPolicy;
use Camunda\Orchestration\Worker\JobWorker;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

/**
 * Issue #198: job-command retry depends on the job lease token, plus the
 * `unfencedFailAndError` switch for fail/throwError without one.
 */
final class JobCommandLeaseRetryTest extends TestCase
{
    private const NOW = 1_800_000_000_000;

    /** @var list<RequestInterface> */
    private array $requests = [];

    /** @var list<array{string, string}> */
    private array $logs = [];

    private ?MockHandler $mock = null;

    public function testLeasedActivationAndCommandsCarryTheToken(): void
    {
        $client = $this->client([$this->activation('7', 'tok-1'), new Response(204)]);
        (new JobWorker($client, $this->options(withLease: true)))->pollOnce(static fn (): array => []);

        self::assertTrue($this->body(0)['withLease']);
        self::assertSame('tok-1', $this->body(1)['jobLeaseToken']);
    }

    public function testActivationWithoutTheOptionDoesNotSendWithLease(): void
    {
        $client = $this->client([$this->activation('7', null), new Response(204)]);
        (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

        self::assertArrayNotHasKey('withLease', $this->body(0));
        self::assertArrayNotHasKey('jobLeaseToken', $this->body(1));
    }

    public function testCompleteWithUnknownOutcomeIsRetriedWithAndWithoutToken(): void
    {
        foreach (['tok-1', null] as $token) {
            $this->reset();
            $client = $this->client([$this->activation('7', $token), JobFixtures::problem(504), new Response(204)]);
            (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

            self::assertSame(['/jobs/activation', '/jobs/7/completion', '/jobs/7/completion'], $this->paths());
            self::assertSame([], $this->warnings(), (string) $token);
        }
    }

    public function testNotFoundOnRetryCountsAsDone(): void
    {
        $client = $this->client([$this->activation('7', null), JobFixtures::problem(504), JobFixtures::problem(404)]);
        (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

        self::assertSame(['/jobs/activation', '/jobs/7/completion', '/jobs/7/completion'], $this->paths());
        self::assertSame([], $this->warnings());
        self::assertSame('debug', $this->logs[0][0]);
    }

    public function testConflictOnRetryOfLeasedCommandCountsAsDone(): void
    {
        $client = $this->client([$this->activation('7', 'tok-1'), JobFixtures::problem(504), JobFixtures::problem(409)]);
        $handled = null;
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action) use (&$handled): null {
                $action->fail(2, 'x');
                $handled = $action->wasHandled();

                return null;
            },
        );

        self::assertTrue($handled);
        self::assertSame(['/jobs/activation', '/jobs/7/failure', '/jobs/7/failure'], $this->paths());
        self::assertSame([], $this->warnings());
        self::assertSame('info', $this->logs[0][0]);
    }

    public function testUnfencedFailIsNotRetriedWhenOff(): void
    {
        foreach (['fail', 'error'] as $method) {
            $this->reset();
            $client = $this->client([$this->activation('7', null), JobFixtures::problem(504)]);
            (new JobWorker($client, $this->options()))->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action) use ($method): null {
                    $method === 'fail' ? $action->fail(1) : $action->error('E');

                    return null;
                },
            );

            self::assertCount(2, $this->paths(), $method);
            self::assertCount(1, $this->warnings(), $method);
        }
    }

    public function testFencedFailAndErrorAreRetried(): void
    {
        foreach (['fail' => '/jobs/7/failure', 'error' => '/jobs/7/error'] as $method => $path) {
            $this->reset();
            $client = $this->client([$this->activation('7', 'tok-1'), JobFixtures::problem(504), new Response(204)]);
            (new JobWorker($client, $this->options()))->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action) use ($method): null {
                    $method === 'fail' ? $action->fail(1) : $action->error('E');

                    return null;
                },
            );

            self::assertSame(['/jobs/activation', $path, $path], $this->paths(), $method);
            self::assertSame([], $this->warnings(), $method);
        }
    }

    public function testWithinLeaseRetriesUnfencedFailUntilDeadlineMinusMargin(): void
    {
        // Deadline NOW + 3000, margin 2000: retries may be sent before NOW + 1000.
        // Each backoff wait takes 400 ms: retries go out at +400 and +800, then +1200 is too late.
        $now = self::NOW;
        $policy = new JobCommandRetryPolicy(
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 2000,
            maxAttempts: 10,
            baseDelayMs: 0,
            maxDelayMs: 0,
            logger: $this->logger(),
            clock: static function () use (&$now): int {
                return $now;
            },
            sleep: static function (int $ms) use (&$now): void {
                $now += 400;
            },
        );
        $queue = [$this->activation('7', null, self::NOW + 3000), ...array_fill(0, 10, JobFixtures::problem(504))];
        $client = $this->client($queue);
        (new JobWorker($client, $this->options(), $policy))->pollOnce(static function (): never {
            throw new \RuntimeException('handler failed');
        });

        self::assertSame(
            ['/jobs/activation', '/jobs/7/failure', '/jobs/7/failure', '/jobs/7/failure'],
            $this->paths(),
            'the handler error gives failJob; it is retried twice, then stops at deadline - margin',
        );
        self::assertCount(1, $this->warnings());
        self::assertStringContainsString('failJob outcome unknown after 3 attempts', $this->warnings()[0]);
    }

    public function testBothRetryLayersShareOneAttemptBudget(): void
    {
        // Not applied, not applied, unknown: repeated, it would be 9 requests if each outer
        // attempt got a fresh HTTP-layer budget.
        $queue = [$this->activation('7', 'tok-1')];
        for ($i = 0; $i < 3; ++$i) {
            array_push($queue, JobFixtures::problem(503), JobFixtures::problem(503), JobFixtures::problem(504));
        }
        $client = $this->client($queue);
        (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

        self::assertSame(1 + 3, 10 - $this->remaining(), 'activation plus 3 completion requests in total');
        self::assertCount(1, $this->warnings());
        self::assertStringContainsString('completeJob outcome unknown after 3 attempts', $this->warnings()[0]);
    }

    public function testNotFoundAfterAnHttpLayerRetryCountsAsDone(): void
    {
        foreach ([404 => null, 409 => 'tok-1'] as $status => $token) {
            $this->reset();
            $client = $this->client([$this->activation('7', $token), JobFixtures::problem(503), JobFixtures::problem($status)]);
            $handled = null;
            (new JobWorker($client, $this->options()))->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action) use (&$handled): null {
                    $action->complete();
                    $handled = $action->wasHandled();

                    return null;
                },
            );

            self::assertTrue($handled, (string) $status);
            self::assertSame(0, $this->remaining(), (string) $status);
            self::assertSame([], $this->warnings(), (string) $status);
        }
    }

    public function testFirstRequestNotFoundStillPropagates(): void
    {
        $client = $this->client([$this->activation('7', null), JobFixtures::problem(404)]);
        $this->expectException(\Camunda\Orchestration\Api\ApiException::class);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): null {
                $action->complete();

                return null;
            },
        );
    }

    public function testHttpLayerResendAfterUnknownOutcomeStopsAtTheLeaseCutoff(): void
    {
        // Deadline NOW + 3000, margin 2000: cutoff NOW + 1000. The 504 is retried at once;
        // that retry gets 503 with Retry-After: 60, and after waiting the cutoff has passed.
        $now = self::NOW;
        $policy = new JobCommandRetryPolicy(
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 2000,
            maxAttempts: 10,
            baseDelayMs: 0,
            maxDelayMs: 0,
            logger: $this->logger(),
            clock: static function () use (&$now): int {
                return $now;
            },
            sleep: static function (int $ms) use (&$now): void {
                $now += $ms;
            },
        );
        $queue = [
            $this->activation('7', null, self::NOW + 3000),
            JobFixtures::problem(504),
            JobFixtures::problem(503)->withHeader('Retry-After', '60'),
            new Response(204),
        ];
        $client = $this->client($queue);
        (new JobWorker($client, $this->options(), $policy))->pollOnce(static function (): never {
            throw new \RuntimeException('handler failed');
        });

        self::assertSame(1, $this->remaining(), 'no failJob is sent after the cutoff');
        self::assertCount(1, $this->warnings());
    }

    public function testNotAppliedResendBeforeAnyUnknownOutcomeIgnoresTheCutoff(): void
    {
        $now = self::NOW + 5000;
        $policy = new JobCommandRetryPolicy(
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 2000,
            maxAttempts: 3,
            baseDelayMs: 0,
            maxDelayMs: 0,
            clock: static fn (): int => $now,
            sleep: static function (int $ms): void {
            },
        );
        $client = $this->client([$this->activation('7', null), JobFixtures::problem(503), new Response(204)]);
        (new JobWorker($client, $this->options(), $policy))->pollOnce(static function (): never {
            throw new \RuntimeException('handler failed');
        });

        self::assertSame(0, $this->remaining());
    }

    public function testExhaustedCommandForTheCurrentJobThroughAnotherActionClientIsNotFailed(): void
    {
        $client = $this->client([$this->activation('7', 'tok-1'), ...array_fill(0, 3, JobFixtures::problem(503))]);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): never {
                $action->client()->jobActions($job)->complete();

                throw new \LogicException('unreachable');
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/7/completion', '/jobs/7/completion', '/jobs/7/completion'],
            $this->paths(),
            'no follow-up failJob',
        );
        self::assertCount(1, $this->warnings());
        self::assertStringContainsString('completeJob outcome unknown after 3 attempts', $this->warnings()[0]);
    }

    public function testFailedCommandForAnotherJobStillFailsTheCurrentJob(): void
    {
        $client = $this->client([$this->activation('7', null), ...array_fill(0, 3, JobFixtures::problem(503)), new Response(204)]);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): never {
                $other = clone $job;
                $other->setJobKey(\Camunda\Orchestration\Semantic\JobKey::of('8'));
                $action->client()->jobActions($other)->complete();

                throw new \LogicException('unreachable');
            },
        );

        self::assertSame(
            ['/jobs/activation', '/jobs/8/completion', '/jobs/8/completion', '/jobs/8/completion', '/jobs/7/failure'],
            $this->paths(),
        );
    }

    public function testJobCommandOutcomesAreClearedAfterDispatch(): void
    {
        $client = $this->client([$this->activation('7', null), ...array_fill(0, 3, JobFixtures::problem(503)), new Response(204)]);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): never {
                $other = clone $job;
                $other->setJobKey(\Camunda\Orchestration\Semantic\JobKey::of('8'));
                $action->client()->jobActions($other)->complete();

                throw new \LogicException('unreachable');
            },
        );

        self::assertNull(JobActionClient::failedCommandFor('8'));
        self::assertFalse(JobActionClient::wasHandledFor('7'));
    }

    public function testStandaloneJobActionsRecordNoProcessWideState(): void
    {
        $client = $this->client([new Response(204), ...array_fill(0, 3, JobFixtures::problem(503))]);
        $job = ObjectSerializer::deserialize($this->job('5', null, self::NOW), ActivatedJobResult::class);
        self::assertInstanceOf(ActivatedJobResult::class, $job);
        $client->jobActions($job)->complete();
        self::assertFalse(JobActionClient::wasHandledFor('5'));

        $other = clone $job;
        $other->setJobKey(\Camunda\Orchestration\Semantic\JobKey::of('6'));
        $failed = null;
        try {
            $client->jobActions($other)->complete();
        } catch (\Camunda\Orchestration\Api\ApiException $e) {
            $failed = $e;
        }
        self::assertNotNull($failed, 'expected the command to fail with an ApiException');
        self::assertSame(503, $failed->getCode());
        self::assertNull(JobActionClient::failedCommandFor('6'));
    }

    public function testCustomClientWithoutRetryMiddlewareStillExhaustsTheBudget(): void
    {
        $queue = [$this->activation('7', 'tok-1'), ...array_fill(0, 3, JobFixtures::problem(504)), new Response(204)];
        $client = $this->client($queue, retryMiddleware: false);
        (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

        self::assertSame(
            ['/jobs/activation', '/jobs/7/completion', '/jobs/7/completion', '/jobs/7/completion'],
            $this->paths(),
        );
        self::assertSame(1, $this->remaining());
    }

    public function testCustomClientWithoutRetryMiddlewareTreats404OnRetryAsDone(): void
    {
        $client = $this->client(
            [$this->activation('7', null), JobFixtures::problem(504), JobFixtures::problem(404)],
            retryMiddleware: false,
        );
        (new JobWorker($client, $this->options()))->pollOnce(static fn (): array => []);

        self::assertSame(['/jobs/activation', '/jobs/7/completion', '/jobs/7/completion'], $this->paths());
        self::assertSame([], $this->warnings());
    }

    public function testFailedCommandForTheCurrentJobIsKeptAfterAnotherJobsCommandFails(): void
    {
        $client = $this->client([
            $this->activation('7', 'tok-1'),
            ...array_fill(0, 3, JobFixtures::problem(503)),
            ...array_fill(0, 3, JobFixtures::problem(503)),
            new Response(204),
        ]);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): array {
                $other = clone $job;
                $other->setJobKey(\Camunda\Orchestration\Semantic\JobKey::of('8'));
                foreach ([$job, $other] as $target) {
                    try {
                        $action->client()->jobActions($target)->complete();
                    } catch (\Camunda\Orchestration\Api\ApiException) {
                    }
                }

                return [];
            },
        );

        self::assertSame(1, $this->remaining(), 'job 7 is not auto-completed');
    }

    public function testTerminalActionThroughAnotherActionClientIsNotRepeated(): void
    {
        foreach (['complete', 'fail'] as $method) {
            $this->reset();
            $client = $this->client([$this->activation('7', 'tok-1'), new Response(204), new Response(204)]);
            (new JobWorker($client, $this->options()))->pollOnce(
                static function (ActivatedJobResult $job, JobActionClient $action) use ($method): array {
                    $method === 'complete'
                        ? $action->client()->jobActions($job)->complete()
                        : $action->client()->jobActions($job)->fail(0, 'no');

                    return [];
                },
            );

            self::assertSame(1, $this->remaining(), $method);
        }
    }

    public function testHandlerErrorAfterTerminalActionThroughAnotherClientDoesNotFailAgain(): void
    {
        $client = $this->client([$this->activation('7', 'tok-1'), new Response(204), new Response(204)]);
        (new JobWorker($client, $this->options()))->pollOnce(
            static function (ActivatedJobResult $job, JobActionClient $action): never {
                $action->client()->jobActions($job)->complete();

                throw new \RuntimeException('after');
            },
        );

        self::assertSame(1, $this->remaining());
    }

    private function remaining(): int
    {
        return $this->mock === null ? 0 : $this->mock->count();
    }

    public function testHandlerErrorStillFailsTheJob(): void
    {
        $client = $this->client([$this->activation('7', 'tok-1'), new Response(204)]);
        (new JobWorker($client, $this->options()))->pollOnce(static function (): never {
            throw new \RuntimeException('boom');
        });

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths());
        self::assertSame('tok-1', $this->body(1)['jobLeaseToken']);
    }

    public function testPrecedenceWorkerThenClientConfigThenEnvThenDefault(): void
    {
        $resolve = $this->resolve(...);
        $env = ['CAMUNDA_JOB_COMMAND_RETRY_UNFENCED' => 'within-lease', 'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS' => '500'];

        $default = $resolve([], []);
        self::assertSame(UnfencedFailAndError::Off, $default->jobCommandRetryUnfencedFailAndError);
        self::assertSame(2000, $default->jobCommandRetryLeaseMarginMs);

        $fromEnv = $resolve([], $env);
        self::assertSame(UnfencedFailAndError::WithinLease, $fromEnv->jobCommandRetryUnfencedFailAndError);
        self::assertSame(500, $fromEnv->jobCommandRetryLeaseMarginMs);

        $explicit = $resolve(['CAMUNDA_JOB_COMMAND_RETRY_UNFENCED' => 'off', 'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS' => '700'], $env);
        self::assertSame(UnfencedFailAndError::Off, $explicit->jobCommandRetryUnfencedFailAndError);
        self::assertSame(700, $explicit->jobCommandRetryLeaseMarginMs);

        $client = CamundaClient::fromConfiguration($explicit, new GuzzleClient());
        $inherited = $client->createJobWorker(new JobWorkerOptions(type: 't'))->jobCommandRetryPolicy();
        self::assertSame(UnfencedFailAndError::Off, $inherited->unfencedFailAndError);
        self::assertSame(700, $inherited->leaseMarginMs);

        $worker = $client->createJobWorker(new JobWorkerOptions(
            type: 't',
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 100,
        ))->jobCommandRetryPolicy();
        self::assertSame(UnfencedFailAndError::WithinLease, $worker->unfencedFailAndError);
        self::assertSame(100, $worker->leaseMarginMs);
    }

    public function testInvalidSwitchValueIsRejected(): void
    {
        $this->expectException(ConfigurationException::class);
        ConfigResolver::resolve(
            overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE', 'CAMUNDA_JOB_COMMAND_RETRY_UNFENCED' => 'always'],
            environment: [],
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidLeaseMargins(): iterable
    {
        yield 'non-numeric' => ['abc'];
        yield 'negative' => ['-1'];
        yield 'decimal' => ['1.5'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidLeaseMargins')]
    public function testInvalidLeaseMarginValueIsRejected(string $value): void
    {
        $this->expectException(ConfigurationException::class);
        ConfigResolver::resolve(
            overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE', 'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS' => $value],
            environment: [],
        );
    }

    public function testNegativeLeaseMarginIsRejectedByThePolicy(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new \Camunda\Orchestration\Worker\JobCommandRetryPolicy(leaseMarginMs: -5000);
    }

    public function testNegativeWorkerLeaseMarginIsRejected(): void
    {
        $client = $this->client([]);
        $this->expectException(\InvalidArgumentException::class);
        $client->createJobWorker(new JobWorkerOptions(type: 't', leaseMarginMs: -1));
    }

    public function testClientJobActionsCarryTheLeaseToken(): void
    {
        $client = $this->client([new Response(204)]);
        $job = ObjectSerializer::deserialize(
            json_decode((string) json_encode($this->job('9', 'tok-9', self::NOW))),
            ActivatedJobResult::class,
        );
        self::assertInstanceOf(ActivatedJobResult::class, $job);
        $client->jobActions($job)->complete(['a' => 1]);

        self::assertSame('tok-9', $this->body(0)['jobLeaseToken']);
    }

    /**
     * @param array<string, string> $overrides
     * @param array<string, string> $env
     */
    private function resolve(array $overrides, array $env): \Camunda\Orchestration\Config\CamundaConfiguration
    {
        return ConfigResolver::resolve(overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE'] + $overrides, environment: $env);
    }

    private function reset(): void
    {
        $this->requests = [];
        $this->logs = [];
    }

    private function options(?bool $withLease = null): JobWorkerOptions
    {
        return new JobWorkerOptions(type: 'greet', logger: $this->logger(), withLease: $withLease);
    }

    private function logger(): LoggerInterface
    {
        $record = function (string $level, string $message): void {
            $this->logs[] = [$level, $message];
        };

        return new class ($record) extends AbstractLogger {
            /** @param \Closure(string, string): void $record */
            public function __construct(private readonly \Closure $record)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->record)(\is_string($level) ? $level : 'unknown', (string) $message);
            }
        };
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(
            static fn (array $log): string => $log[1],
            array_filter($this->logs, static fn (array $log): bool => $log[0] === 'warning'),
        ));
    }

    /** @return array<string, mixed> */
    private function job(string $key, ?string $token, int $deadline): array
    {
        $job = JobFixtures::job($key);
        $job['deadline'] = $deadline;
        if ($token !== null) {
            $job['jobLeaseToken'] = $token;
        }

        return $job;
    }

    private function activation(string $key, ?string $token, int $deadline = self::NOW): Response
    {
        return new Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode(['jobs' => [$this->job($key, $token, $deadline)]]),
        );
    }

    /** @param list<Response> $queue */
    private function client(array $queue, bool $retryMiddleware = true): CamundaClient
    {
        $this->mock = new MockHandler($queue);
        $stack = HandlerStack::create($this->mock);
        if ($retryMiddleware) {
            $stack->push(new RetryMiddleware(3, 0, 0, static fn (): float => 0.0));
        }
        $stack->push(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $this->requests[] = $request;

                return $handler($request, $options);
            };
        });

        return CamundaClient::fromConfiguration(
            ConfigResolver::resolve(
                overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE', 'CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS' => '0'],
                environment: [],
            ),
            new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
        );
    }

    /** @return array<string, mixed> */
    private function body(int $index): array
    {
        $body = $this->requests[$index]->getBody();
        $body->rewind();
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($body->getContents(), true);

        return $decoded;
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
