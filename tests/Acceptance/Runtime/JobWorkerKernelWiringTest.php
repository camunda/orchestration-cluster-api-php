<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Tests\Acceptance\Runtime;

use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Config\UnfencedFailAndError;
use Camunda\Orchestration\Tests\Support\JobFixtures;
use Camunda\Orchestration\Tests\Support\RecordingGuzzle;
use Camunda\Orchestration\Worker\JobCommandRetryPolicy;
use Camunda\Orchestration\Worker\JobFailureException;
use Camunda\Orchestration\Worker\JobWorker;
use Camunda\Orchestration\Worker\JobWorkerOptions;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

/**
 * Issue #208: the worker sizes batches, tracks slots and decides retries by calling the
 * contract kernel in `src/Contract`, whose behaviour the golden traces pin.
 */
final class JobWorkerKernelWiringTest extends TestCase
{
    private RecordingGuzzle $http;

    protected function setUp(): void
    {
        $this->http = new RecordingGuzzle();
    }

    public function testActivationBackpressureShrinksTheNextBatchThroughTheKernelLimit(): void
    {
        $worker = $this->worker([
            JobFixtures::problem(503, 'RESOURCE_EXHAUSTED', 'Broker is under backpressure'),
            JobFixtures::activation(),
        ], new JobWorkerOptions(type: 'greet', maxJobs: 32, pollIntervalMs: 0));

        try {
            $worker->pollOnce(static fn (): null => null);
            self::fail('expected the 503 to surface');
        } catch (ApiException $e) {
            self::assertSame(503, $e->getCode());
        }
        // AIMD: min(32 - 1, floor((32 * 9 + 5) / 10)) = 29.
        self::assertSame(29, $worker->contractState()['backpressure']->currentLimit);

        $worker->pollOnce(static fn (): null => null);

        self::assertSame(32, $this->http->jsonBody(0)['maxJobsToActivate']);
        self::assertSame(29, $this->http->jsonBody(1)['maxJobsToActivate']);
        self::assertSame(1, $worker->contractState()['backpressure']->healthyStreak);
    }

    public function testSlotsAreReservedForABatchAndReleasedAfterEachJob(): void
    {
        $worker = $this->worker([
            JobFixtures::activation('1', '2'),
            new Response(204),
            new Response(204),
        ], new JobWorkerOptions(type: 'greet', maxJobs: 4));
        $seen = [];

        $worker->pollOnce(static function () use ($worker, &$seen): null {
            $seen[] = $worker->contractState()['slots']->inFlight;

            return null;
        });

        self::assertSame([2, 1], $seen);
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
        self::assertSame(4, $worker->contractState()['slots']->capacity);
    }

    public function testAnOversizedBatchReservesASlotForEveryJobPastTheFreeOnes(): void
    {
        // The broker returned more jobs than free slots: reserve() takes only 2, and the
        // jobs past them must reserve their own slot rather than run unaccounted for.
        $worker = $this->worker([
            JobFixtures::activation('1', '2', '3', '4', '5'),
            ...array_fill(0, 5, new Response(204)),
        ], new JobWorkerOptions(type: 'greet', maxJobs: 2));
        $seen = [];

        $worker->pollOnce(static function () use ($worker, &$seen): null {
            $seen[] = $worker->contractState()['slots']->inFlight;

            return null;
        });

        self::assertSame([2, 1, 1, 1, 1], $seen);
        self::assertSame(0, $worker->contractState()['slots']->inFlight);
    }

    public function testADispatchErrorReleasesTheWholeBatchsReservations(): void
    {
        $worker = $this->worker([
            JobFixtures::activation('1', '2', '3', '4'),
            JobFixtures::problem(404, 'NOT_FOUND', 'Job not found'),
        ], new JobWorkerOptions(type: 'greet', maxJobs: 4));

        $caught = null;
        try {
            $worker->pollOnce(static fn (): null => null);
        } catch (\Camunda\Orchestration\Api\ApiException $e) {
            $caught = $e;
        }

        self::assertNotNull($caught, 'expected the completion error to surface');
        self::assertSame(404, $caught->getCode());

        self::assertSame(0, $worker->contractState()['slots']->inFlight);
        self::assertSame(4, $worker->contractState()['slots']->freeSlots());
    }

    public function testRetryPolicyClampsTheBaseDelayToACapBelowIt(): void
    {
        $policy = static fn (int $cap): JobCommandRetryPolicy => new JobCommandRetryPolicy(
            maxAttempts: 3,
            baseDelayMs: 100,
            maxDelayMs: $cap,
            clock: static fn (): int => 10_000,
            random: static fn (): float => 0.99,
        );

        self::assertSame(9, $policy(10)->nextDelayMs('completeJob', false, 0, 1, 504));
        self::assertSame(0, $policy(0)->nextDelayMs('completeJob', false, 0, 1, 504));
    }

    public function testRaisedHandlerFailsWithTheKernelsRetryCount(): void
    {
        $worker = $this->worker([JobFixtures::activation('7'), new Response(204)]);

        $worker->pollOnce(static function (): never {
            throw new \RuntimeException('boom');
        });

        // JobFixtures activates with 3 retries; Decide_Handler(raised) is retries - 1.
        self::assertSame(2, $this->http->jsonBody(1)['retries'] ?? null);
    }

    public function testJobFailureExceptionRetriesComeFromTheKernel(): void
    {
        self::assertSame(4, (new JobFailureException('x', retries: 4))->toRequest(3)->getRetries());
        self::assertSame(2, (new JobFailureException('x'))->toRequest(3)->getRetries());
        self::assertSame(0, (new JobFailureException('x'))->toRequest(0)->getRetries());
    }

    public function testRetryPolicyFollowsTheKernelStep(): void
    {
        $policy = new JobCommandRetryPolicy(
            unfencedFailAndError: UnfencedFailAndError::WithinLease,
            leaseMarginMs: 1000,
            maxAttempts: 3,
            baseDelayMs: 100,
            maxDelayMs: 2000,
            clock: static fn (): int => 10_000,
            random: static fn (): float => 0.999999,
        );

        // Step: retry with the kernel's backoff ceiling (base * 2^(attempt-1)), jittered.
        self::assertSame(99, $policy->nextDelayMs('completeJob', false, 0, 1, 504));
        self::assertSame(199, $policy->nextDelayMs('completeJob', false, 0, 2, 504));
        // Attempt budget spent: giveUp.
        self::assertNull($policy->nextDelayMs('completeJob', false, 0, 3, 504));
        // Unfenced fail: within the cutoff (now < deadline - margin) retries, past it stops.
        self::assertSame(99, $policy->nextDelayMs('failJob', false, 20_000, 1, 504));
        self::assertNull($policy->nextDelayMs('failJob', false, 11_000, 1, 504));
        // Fenced fail retries past the cutoff.
        self::assertSame(99, $policy->nextDelayMs('failJob', true, 0, 1, 504));
    }

    /**
     * @param list<\Psr\Http\Message\ResponseInterface|\Throwable> $queue
     */
    private function worker(array $queue, ?JobWorkerOptions $options = null): JobWorker
    {
        return $this->http->client($queue)->createJobWorker($options ?? new JobWorkerOptions(type: 'greet'));
    }
}
