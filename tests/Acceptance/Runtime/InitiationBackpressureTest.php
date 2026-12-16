<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Api\Model\MessagePublicationRequest;
use Camunda\Orchestration\Api\Model\ProblemDetail;
use Camunda\Orchestration\Api\Model\ProcessInstanceCreationInstructionByKey;
use Camunda\Orchestration\Api\Model\SignalBroadcastRequest;
use Camunda\Orchestration\Auth\AuthProviderFactory;
use Camunda\Orchestration\CamundaAsyncClient;
use Camunda\Orchestration\CamundaClient;
use Camunda\Orchestration\Config\CamundaConfiguration;
use Camunda\Orchestration\Config\ConfigResolver;
use Camunda\Orchestration\Exception\BackpressureException;
use Camunda\Orchestration\Exception\ConfigurationException;
use Camunda\Orchestration\Http\HttpClientFactory;
use Camunda\Orchestration\Http\RetryMiddleware;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * Initiating calls on 429/503 (issue #293, Ada contract `initiate.fail-fast` and
 * `initiate.retry-backpressure`): sent once and raise {@see BackpressureException} by
 * default; retried with the ordinary backoff and budget when
 * `CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE` is on.
 */
final class InitiationBackpressureTest extends TestCase
{
    /** @var list<RequestInterface> */
    private array $sent = [];

    /**
     * @return iterable<string, array{callable(CamundaClient): mixed}>
     */
    public static function initiatingCalls(): iterable
    {
        yield 'createProcessInstance' => [static fn (CamundaClient $c): mixed => $c->createProcessInstance(
            new ProcessInstanceCreationInstructionByKey(['processDefinitionKey' => '2251799813685249']),
        )];
        yield 'deployResource' => [static fn (CamundaClient $c): mixed => $c->createDeployment([new \SplFileObject(__FILE__, 'r')])];
        yield 'publishMessage' => [static fn (CamundaClient $c): mixed => $c->publishMessage(
            new MessagePublicationRequest(['name' => 'my-message']),
        )];
        yield 'broadcastSignal' => [static fn (CamundaClient $c): mixed => $c->broadcastSignal(
            new SignalBroadcastRequest(['signalName' => 'my-signal']),
        )];
    }

    /**
     * @return iterable<string, array{callable(CamundaClient): mixed, int}>
     */
    public static function initiatingCallsAndStatuses(): iterable
    {
        foreach (self::initiatingCalls() as $name => [$call]) {
            yield "$name 429" => [$call, 429];
            yield "$name 503" => [$call, 503];
        }
    }

    /**
     * @param callable(CamundaClient): mixed $call
     */
    #[DataProvider('initiatingCallsAndStatuses')]
    public function testDefaultSendsOnceAndRaisesTheTypedBackpressureError(callable $call, int $status): void
    {
        $client = $this->client([], [self::problem($status), self::ok()]);

        try {
            $call($client);
            self::fail('Expected a BackpressureException');
        } catch (BackpressureException $e) {
            self::assertSame($status, $e->getCode());
            self::assertSame(1, $e->getAttempts());
            self::assertInstanceOf(ProblemDetail::class, $e->getResponseObject());
        }
        self::assertCount(1, $this->sent);
    }

    /**
     * @param callable(CamundaClient): mixed $call
     */
    #[DataProvider('initiatingCallsAndStatuses')]
    public function testOptInRetriesWithTheCallRetryBudgetAndSucceedsWhenTheServerRecovers(callable $call, int $status): void
    {
        $client = $this->client(
            ['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'],
            [self::problem($status), self::problem($status), self::ok()],
        );

        $call($client);

        self::assertCount(3, $this->sent);
        $bodies = array_map(static fn (RequestInterface $r): string => (string) $r->getBody(), $this->sent);
        self::assertSame($bodies[0], $bodies[2], 'every attempt sends the same body');
    }

    /**
     * @param callable(CamundaClient): mixed $call
     */
    #[DataProvider('initiatingCalls')]
    public function testOptInRaisesBackpressureWhenTheBudgetIsSpent(callable $call): void
    {
        $client = $this->client(
            ['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'],
            [self::problem(429), self::problem(503), self::problem(429), self::ok()],
        );

        try {
            $call($client);
            self::fail('Expected a BackpressureException');
        } catch (BackpressureException $e) {
            self::assertSame(429, $e->getCode());
            self::assertSame(3, $e->getAttempts());
        }
        self::assertCount(3, $this->sent);
    }

    public function testFailFastHoldsWhenRetriesAreDisabledAltogether(): void
    {
        $client = $this->client(['CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS' => '1', 'CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'], [self::problem(429)]);

        $this->expectException(BackpressureException::class);
        $client->publishMessage(new MessagePublicationRequest(['name' => 'm']));
    }

    public function testAsyncClientRejectsWithTheTypedBackpressureError(): void
    {
        $config = $this->config([]);
        $guzzle = HttpClientFactory::create($config, AuthProviderFactory::fromConfiguration($config), $this->recording([self::problem(503)]));
        $client = CamundaAsyncClient::fromConfiguration($config, $guzzle);

        $this->expectException(BackpressureException::class);
        $client->broadcastSignal(new SignalBroadcastRequest(['signalName' => 's']))->wait();
    }

    public function testOtherInitiatingCallErrorsAreReturnedAfterOneAttempt(): void
    {
        $client = $this->client(['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'], [self::problem(500, 'RESOURCE_EXHAUSTED'), self::ok()]);

        try {
            $result = $client->publishMessage(new MessagePublicationRequest(['name' => 'm']));
            self::assertInstanceOf(ProblemDetail::class, $result);
        } catch (BackpressureException $e) {
            self::fail('A 500 is not backpressure for an initiating call: ' . $e->getMessage());
        } catch (ApiException $e) {
            self::assertSame(500, $e->getCode());
        }
        self::assertCount(1, $this->sent);
    }

    public function testNonInitiatingCallsKeepTheirRetryRules(): void
    {
        $middleware = new RetryMiddleware(3, 0, 0);
        $sent = 0;
        $outcomes = [self::problem(429), self::ok()];
        $handler = static function () use (&$sent, &$outcomes) {
            ++$sent;

            return \GuzzleHttp\Promise\Create::promiseFor(array_shift($outcomes));
        };

        $response = $middleware($handler)(new Request('POST', 'http://cluster/v2/process-instances/search', [], '{}'), [])->wait();

        self::assertInstanceOf(Response::class, $response);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $sent);
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function paths(): iterable
    {
        yield 'create' => ['POST', 'http://c/v2/process-instances', true];
        yield 'deploy' => ['POST', 'http://c/v2/deployments', true];
        yield 'publish' => ['POST', 'http://c/v2/messages/publication', true];
        yield 'broadcast' => ['POST', 'http://c/v2/signals/broadcast', true];
        yield 'trailing slash' => ['POST', 'http://c/base/v2/process-instances/', true];
        yield 'search' => ['POST', 'http://c/v2/process-instances/search', false];
        yield 'statistics' => ['POST', 'http://c/v2/process-definitions/statistics/process-instances', false];
        yield 'correlate' => ['POST', 'http://c/v2/messages/correlation', false];
        yield 'get' => ['GET', 'http://c/v2/deployments', false];
    }

    #[DataProvider('paths')]
    public function testRecognisesInitiatingCalls(string $method, string $uri, bool $initiating): void
    {
        self::assertSame($initiating, RetryMiddleware::isInitiatingCall(new Request($method, $uri)));
    }

    public function testOptInIsOffByDefaultAndResolvedFromTheEnvironment(): void
    {
        self::assertFalse($this->config([])->retryInitiationBackpressure);
        self::assertTrue($this->config(['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'])->retryInitiationBackpressure);
        self::assertTrue($this->config(['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'TRUE'])->retryInitiationBackpressure);
        self::assertFalse($this->config(['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'off'])->retryInitiationBackpressure);
        self::assertTrue(ConfigResolver::resolve(
            overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE'],
            environment: ['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'on'],
        )->retryInitiationBackpressure);
        self::assertTrue((new CamundaConfiguration('http://localhost:8080/v2', 'NONE', retryInitiationBackpressure: true))->retryInitiationBackpressure);
    }

    public function testRejectsAnInvalidOptInValue(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE');
        $this->config(['CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE' => 'sometimes']);
    }

    // ------------------------------------------------------------------

    /**
     * @param array<string, string> $overrides
     */
    private function config(array $overrides): CamundaConfiguration
    {
        return ConfigResolver::resolve(
            overrides: ['CAMUNDA_AUTH_STRATEGY' => 'NONE', 'CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS' => '0', 'CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS' => '0'] + $overrides,
            environment: [],
        );
    }

    /**
     * @param array<string, string> $overrides
     * @param list<Response> $responses
     */
    private function client(array $overrides, array $responses): CamundaClient
    {
        $config = $this->config($overrides);
        $guzzle = HttpClientFactory::create($config, AuthProviderFactory::fromConfiguration($config), $this->recording($responses));

        return CamundaClient::fromConfiguration($config, $guzzle);
    }

    /**
     * @param list<Response> $responses
     */
    private function recording(array $responses): callable
    {
        $this->sent = [];
        $mock = new MockHandler($responses);

        return function (RequestInterface $request, array $options) use ($mock) {
            // getContents() reads from the current position and leaves the body consumed,
            // so a retry that does not rewind the request would record an empty payload.
            $this->sent[] = $request->withBody(\GuzzleHttp\Psr7\Utils::streamFor($request->getBody()->getContents()));

            return $mock($request, $options);
        };
    }

    private static function problem(int $status, string $title = 'RESOURCE_EXHAUSTED'): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/problem+json'],
            (string) json_encode(['type' => 'about:blank', 'title' => $title, 'status' => $status, 'detail' => 'busy']),
        );
    }

    private static function ok(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], '{}');
    }
}
