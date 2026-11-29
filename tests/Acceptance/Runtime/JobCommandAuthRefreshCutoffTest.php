<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Auth\AuthProvider;
use Camunda\Orchestration\CamundaClient;
use Camunda\Orchestration\Config\ConfigResolver;
use Camunda\Orchestration\Config\UnfencedFailAndError;
use Camunda\Orchestration\Exception\RetryExhaustedException;
use Camunda\Orchestration\Http\AuthMiddleware;
use Camunda\Orchestration\Http\JobCommandRetryScope;
use Camunda\Orchestration\Http\RetryMiddleware;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Worker\JobCommandRetryPolicy;
use Camunda\Orchestration\Worker\JobWorker;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Issue #200: an OAuth token refresh that blocks while a job command is resent must not
 * push the retry past the lease cutoff. The cutoff is re-checked after the auth headers
 * are obtained, immediately before the request reaches the transport.
 */
final class JobCommandAuthRefreshCutoffTest extends TestCase
{
    private const NOW = 1_800_000_000_000;

    private int $now = self::NOW;

    /** @var list<string> */
    private array $paths = [];

    public function testRetryDelayedPastTheCutoffByAuthRefreshIsDropped(): void
    {
        // Deadline NOW + 3000, margin 2000: cutoff NOW + 1000. The failJob gets 504; the
        // retry passes the cutoff check, then the token refresh takes 5 s.
        $mock = $this->sendFailJob([1 => 5000], [JobFixtures::problem(504), new Response(204)]);

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths, 'no failJob is sent after the cutoff');
        self::assertSame(1, $mock->count(), 'the queued response for the retry was never consumed');
    }

    public function testHttpLayerResendDelayedPastTheCutoffByAuthRefreshIsDropped(): void
    {
        // 504 (unknown outcome), the action client resends; that gets 503 (not applied), the
        // HTTP layer resends after no wait, but the refresh before it takes 5 s.
        $mock = $this->sendFailJob([2 => 5000], [JobFixtures::problem(504), JobFixtures::problem(503), new Response(204)]);

        self::assertSame(['/jobs/activation', '/jobs/7/failure', '/jobs/7/failure'], $this->paths);
        self::assertSame(1, $mock->count());
    }

    public function testFastRefreshStillRetriesWithinTheLease(): void
    {
        $mock = $this->sendFailJob([1 => 100], [JobFixtures::problem(504), new Response(204)]);

        self::assertSame(['/jobs/activation', '/jobs/7/failure', '/jobs/7/failure'], $this->paths);
        self::assertSame(0, $mock->count());
    }

    public function testFirstSendIsNotBlockedBySlowRefresh(): void
    {
        // No unknown outcome yet: the first request goes out whatever the time.
        $mock = $this->sendFailJob([0 => 5000], [new Response(204)]);

        self::assertSame(['/jobs/activation', '/jobs/7/failure'], $this->paths);
        self::assertSame(0, $mock->count());
    }

    /**
     * A stack with AuthMiddleware but no RetryMiddleware: the action client counts each send
     * after it returns, so a dropped retry was never pre-counted and must not take back the
     * earlier, real send.
     */
    public function testDropInAuthOnlyStackKeepsTheEarlierSendCounted(): void
    {
        $scope = new JobCommandRetryScope(10, self::NOW, static fn (): int => self::NOW + 1, static function (int $ms): void {
        });
        $scope->recordUncountedSend();
        $scope->markOutcomeUnknown();
        $auth = new class () implements AuthProvider {
            public function getHeaders(): array
            {
                return [];
            }
        };
        $handler = (new AuthMiddleware($auth))(static fn (): never => throw new \LogicException('must not be sent'));
        $request = new Request('POST', 'http://localhost/v2/jobs/7/failure');

        $failure = null;
        $scope->run(static function () use ($handler, $request, &$failure): void {
            try {
                $promise = $handler($request, []);
                self::assertInstanceOf(\GuzzleHttp\Promise\PromiseInterface::class, $promise);
                $promise->wait();
            } catch (RetryExhaustedException $e) {
                $failure = $e;
            }
        });

        self::assertInstanceOf(RetryExhaustedException::class, $failure);
        self::assertSame(1, $failure->getAttempts());
        self::assertSame(1, $scope->sent());
        self::assertSame(2, $scope->handled());
    }

    /**
     * A pre-counted request (RetryMiddleware in the stack) that is dropped is taken back.
     */
    public function testDropOfPreCountedRequestIsTakenBack(): void
    {
        $scope = new JobCommandRetryScope(10, self::NOW, static fn (): int => self::NOW + 1, static function (int $ms): void {
        });
        $scope->recordSend();
        $scope->dispatched();
        $scope->markOutcomeUnknown();
        $scope->recordSend();
        $scope->cancelSend();

        self::assertSame(1, $scope->sent());
        self::assertSame(2, $scope->handled());
    }

    /**
     * @param array<int, int> $refreshMsByCommandCall How long the auth provider blocks on
     *        the n-th (0-based) job command request.
     * @param list<Response> $commandResponses
     */
    private function sendFailJob(array $refreshMsByCommandCall, array $commandResponses): MockHandler
    {
        $job = JobFixtures::job('7');
        $job['deadline'] = self::NOW + 3000;
        $activation = new Response(200, ['Content-Type' => 'application/json'], (string) json_encode(['jobs' => [$job]]));
        $mock = new MockHandler([$activation, ...$commandResponses]);
        $stack = HandlerStack::create($mock);
        $stack->push(new RetryMiddleware(10, 0, 0, static fn (): float => 0.0));
        // Call 0 authenticates the activation; call n + 1 the n-th job command request.
        $calls = 0;
        $auth = new class (function () use (&$calls, $refreshMsByCommandCall): void {
            $this->now += $refreshMsByCommandCall[$calls - 1] ?? 0;
            ++$calls;
        }) implements AuthProvider {
            /** @param \Closure(): void $refresh Simulates a blocking token refresh. */
            public function __construct(private readonly \Closure $refresh)
            {
            }

            public function getHeaders(): array
            {
                ($this->refresh)();

                return ['Authorization' => 'Bearer t'];
            }
        };
        $stack->push(new AuthMiddleware($auth));
        $stack->push(function (callable $handler): callable {
            return function (RequestInterface $request, array $options) use ($handler) {
                $this->paths[] = (string) preg_replace('#^.*?(/jobs/)#', '$1', $request->getUri()->getPath());

                return $handler($request, $options);
            };
        });

        $client = CamundaClient::fromConfiguration(
            ConfigResolver::resolve(overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE'], environment: []),
            new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
        );
        $now = &$this->now;
        $policy = new JobCommandRetryPolicy(
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 2000,
            maxAttempts: 10,
            baseDelayMs: 0,
            maxDelayMs: 0,
            clock: static function () use (&$now): int {
                return $now;
            },
            sleep: static function (int $ms) use (&$now): void {
                $now += $ms;
            },
        );
        (new JobWorker($client, new JobWorkerOptions(type: 'greet'), $policy))
            ->pollOnce(static function (): never {
                throw new \RuntimeException('handler failed');
            });

        return $mock;
    }
}
