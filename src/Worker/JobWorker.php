<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Api\Api\JobApi;
use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\Api\Model\JobActivationRequest;
use Camunda\Orchestration\Api\Model\JobCompletionRequest;
use Camunda\Orchestration\Api\Model\ProblemDetail;
use Camunda\Orchestration\Api\Model\TenantFilterEnum;
use Camunda\Orchestration\CamundaClient;
use Camunda\Orchestration\Contract\BackpressureState;
use Camunda\Orchestration\Contract\HandlerDecision;
use Camunda\Orchestration\Contract\Retry;
use Camunda\Orchestration\Contract\SlotState;
use Camunda\Orchestration\Exception\RetryExhaustedException;

/**
 * A long-polling job worker.
 *
 * The worker repeatedly activates jobs of a configured type and dispatches each to a
 * handler. Handlers may act on the job explicitly through a {@see JobActionClient}, or
 * rely on auto-completion (see {@see JobWorkerOptions::$autoComplete}).
 *
 * ```php
 * $worker = $client->createJobWorker(new JobWorkerOptions(type: 'process-payment'));
 * $worker->run(function (ActivatedJobResult $job, JobActionClient $action): array {
 *     // ... do work ...
 *     return ['status' => 'paid'];
 * });
 * ```
 *
 * When {@see JobWorkerOptions::$forked} is enabled and ext-pcntl is available, each job
 * is processed in a forked child process, bounded to `maxJobs` concurrent children.
 */
final class JobWorker
{
    private bool $running = false;

    private readonly JobCommandRetryPolicy $retryPolicy;

    /**
     * Activated jobs this worker holds against `maxJobs` (issue #208). Changed only
     * through the contract kernel ({@see SlotState}).
     */
    private SlotState $slots;

    /**
     * The activation AIMD limit (issue #208). Only `activate` is admitted against it;
     * job commands are never gated. Changed only through {@see BackpressureState}.
     */
    private BackpressureState $backpressure;

    /** Base of the activation error backoff, in milliseconds (issue #267). */
    public const ACTIVATION_BACKOFF_BASE_MS = 2000;

    /** Cap of the activation error backoff, in milliseconds (issue #267). */
    public const ACTIVATION_BACKOFF_CAP_MS = 60000;

    /** Set when the last {@see activate()} call failed, so {@see run()} can tell activation errors from job-command errors. */
    private bool $activationFailed = false;
    private bool $absorbCommandErrors = false;

    /** Job commands rejected inside {@see run()} because the job was gone (404) or no longer actionable (409). */
    private int $jobCommandRejections = 0;

    /** @var \Closure(int): void */
    private \Closure $sleep;

    /** @var \Closure(): float */
    private \Closure $random;

    /**
     * @param JobCommandRetryPolicy|null $retryPolicy Overrides the policy resolved from the
     *        worker options and client configuration (for tests).
     * @param (\Closure(int): void)|null $sleep Waits the given milliseconds (for tests).
     * @param (\Closure(): float)|null $random Jitter source in [0, 1) (for tests).
     */
    public function __construct(
        private readonly CamundaClient $client,
        private readonly JobWorkerOptions $options,
        ?JobCommandRetryPolicy $retryPolicy = null,
        ?\Closure $sleep = null,
        ?\Closure $random = null,
    ) {
        $this->sleep = $sleep ?? static function (int $ms): void {
            if ($ms > 0) {
                usleep($ms * 1000);
            }
        };
        $this->random = $random ?? static fn (): float => random_int(0, 0x7FFFFFFF) / 0x80000000;
        $this->retryPolicy = $retryPolicy ?? JobCommandRetryPolicy::fromConfiguration(
            $client->configuration(),
            $options->unfencedFailAndError,
            $options->leaseMarginMs,
            $options->logger,
        );
        $capacity = max(1, $options->maxJobs);
        $this->slots = SlotState::make($capacity);
        $this->backpressure = BackpressureState::make(BackpressureState::activationFloor($capacity), $capacity);
    }

    /**
     * The worker's slot and activation-limit state, for tests.
     *
     * @return array{slots: SlotState, backpressure: BackpressureState}
     *
     * @internal
     */
    public function contractState(): array
    {
        return ['slots' => $this->slots, 'backpressure' => $this->backpressure];
    }

    /**
     * How many job commands {@see run()} has absorbed because the job was gone (HTTP 404)
     * or already completed, failed or timed out (HTTP 409); each such job was skipped and
     * the rest of its batch still dispatched (issue #267).
     *
     * The count is per process. With `forked: true` each job runs in a child process,
     * so its rejections are counted (and logged) there and this parent-side counter
     * stays at 0; rely on the worker's rejection log lines instead.
     */
    public function jobCommandRejections(): int
    {
        return $this->jobCommandRejections;
    }

    /**
     * The job-command retry policy this worker applies (issue #198).
     *
     * @internal
     */
    public function jobCommandRetryPolicy(): JobCommandRetryPolicy
    {
        return $this->retryPolicy;
    }

    /**
     * Run the worker loop until {@see stop()} is called or a signal interrupts it.
     *
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    public function run(callable|JobHandler $handler): void
    {
        try {
            $this->runLoop($handler);
        } finally {
            $this->absorbCommandErrors = false;
        }
    }

    /**
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    private function runLoop(callable|JobHandler $handler): void
    {
        $this->running = true;
        $this->absorbCommandErrors = true;
        $consecutiveErrors = 0;
        while ($this->isRunning()) {
            $this->activationFailed = false;
            try {
                $processed = $this->pollOnce($handler);
            } catch (ApiException $exception) {
                if (!$this->lastPollFailedActivation()) {
                    // A job command failed (e.g. a 404: the job is gone). Its slot is
                    // already released; the job is settled for this worker (issue #267).
                    $message = sprintf('Job command failed (%s); the worker keeps polling', self::failureMessage($exception));
                    // A 404 was already logged as "job not found" by the dispatch path.
                    $exception->getCode() === 404 ? $this->debug($message) : $this->warn($message);

                    continue;
                }
                $status = $exception->getCode();
                if (\in_array($status, [400, 401, 403], true)) {
                    $this->warn(sprintf('Job activation failed with non-retryable HTTP %d; stopping the worker (%s)', $status, self::failureMessage($exception)));
                    $this->running = false;

                    throw $exception;
                }
                ++$consecutiveErrors;
                $delay = self::activationBackoffMs($consecutiveErrors, ($this->random)());
                $this->warn(sprintf(
                    'Job activation failed (%s); retrying in %d ms (consecutive error %d)',
                    $status === 0 ? 'no response' : 'HTTP ' . $status,
                    $delay,
                    $consecutiveErrors,
                ));
                if ($this->isRunning()) {
                    ($this->sleep)($delay);
                }

                continue;
            }
            $consecutiveErrors = 0;
            if ($processed === 0 && $this->isRunning() && $this->options->pollIntervalMs > 0) {
                ($this->sleep)($this->options->pollIntervalMs);
            }
        }
    }

    /**
     * The wait before re-polling after the `$consecutiveErrors`-th activation error in a row:
     * base 2000 ms doubled per consecutive error, capped at 60 s, with equal jitter (uniform
     * in [d/2, d]).
     *
     * @param float $random A value in [0, 1).
     *
     * @internal
     */
    public static function activationBackoffMs(int $consecutiveErrors, float $random): int
    {
        $exponent = min(max(0, $consecutiveErrors - 1), 16);
        $ceiling = min(self::ACTIVATION_BACKOFF_CAP_MS, self::ACTIVATION_BACKOFF_BASE_MS * (2 ** $exponent));
        $half = intdiv($ceiling, 2);
        $random = min(max($random, 0.0), 1.0);

        return $half + (int) floor(($ceiling - $half) * $random);
    }

    /**
     * Re-read the activation-failure flag set by {@see activate()} during the last poll.
     */
    private function lastPollFailedActivation(): bool
    {
        return $this->activationFailed;
    }

    /**
     * Re-read the running flag; a handler or signal handler may call {@see stop()}.
     */
    private function isRunning(): bool
    {
        return $this->running;
    }

    /**
     * Signal the worker loop to stop after the current iteration.
     */
    public function stop(): void
    {
        $this->running = false;
    }

    /**
     * Activate a single batch of jobs and dispatch them to the handler.
     *
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     * @return int The number of jobs processed in this poll.
     *
     * @phpstan-impure
     */
    public function pollOnce(callable|JobHandler $handler): int
    {
        // The kernel sizes the batch: free slots, bounded by the activation AIMD limit.
        // This worker is synchronous, so no other activation is outstanding.
        $batch = $this->slots->requestedBatchSize($this->backpressure->currentLimit);
        if ($batch === 0 || !$this->backpressure->admits('activate', 0)) {
            return 0;
        }
        $jobs = $this->activate($batch);
        if ($jobs === []) {
            return 0;
        }
        $forked = $this->options->forked && \function_exists('pcntl_fork');
        $children = 0;
        // The batch reserves what slots are free; reserve() may take fewer than the batch
        // holds (an oversized activation, forked waves past maxJobs). A job with no batch
        // reservation left reserves its own slot just before dispatch, so every running
        // job stays accounted for and reaping releases only reservations actually taken.
        // `$batchReserved`: batch reservations not yet handed to a job; `$childReserved`:
        // reservations held by live children; `$pending`: the current job's reservation.
        [$batchReserved, $this->slots] = $this->slots->reserve(\count($jobs));
        $childReserved = 0;
        $pending = 0;

        try {
            foreach ($jobs as $job) {
                if ($batchReserved > 0) {
                    --$batchReserved;
                    $pending = 1;
                } else {
                    [$pending, $this->slots] = $this->slots->reserve(1);
                }
                if ($forked) {
                    $pid = pcntl_fork();
                    if ($pid === -1) {
                        $taken = $pending;
                        $pending = 0;
                        $this->dispatchAndRelease($handler, $job, $taken);
                    } elseif ($pid === 0) {
                        $this->runChild($handler, $job);
                    } else {
                        ++$children;
                        $childReserved += $pending;
                        $pending = 0;
                        if ($children >= $this->options->maxJobs) {
                            [$reaping, $releasing] = [$children, $childReserved];
                            $children = 0;
                            $childReserved = 0;
                            $this->reap($reaping, $releasing);
                        }
                    }
                } else {
                    $taken = $pending;
                    $pending = 0;
                    $this->dispatchAndRelease($handler, $job, $taken);
                }
            }
        } finally {
            if ($children > 0) {
                $this->reap($children, $childReserved);
            }
            if ($pending + $batchReserved > 0) {
                [, $this->slots] = $this->slots->release($pending + $batchReserved);
            }
        }

        return \count($jobs);
    }

    /**
     * @return list<ActivatedJobResult>
     *
     * @throws ApiException When activation fails (e.g. broker backpressure `503`).
     *         The generated sync API returns error statuses as a `ProblemDetail`
     *         value; the worker converts that into an exception so callers can
     *         back off instead of mistaking the failure for an empty batch
     *         (issue #85).
     */
    private function activate(int $batch): array
    {
        $request = new JobActivationRequest();
        $request->setType($this->options->type);
        $request->setMaxJobsToActivate($batch);
        $request->setTimeout($this->options->timeoutMs);
        $request->setRequestTimeout($this->options->requestTimeoutMs);
        $request->setWorker($this->options->workerName ?? 'camunda-orchestration-php');
        if ($this->options->fetchVariables !== []) {
            $request->setFetchVariable($this->options->fetchVariables);
        }
        // An explicit worker tenant list wins; otherwise activate for the client's
        // default tenant(s) — `<default>` when none is configured (issue #138). With
        // the ASSIGNED filter the server picks the tenants, so no default is added.
        if ($this->options->tenantIds !== []) {
            $request->setTenantIds($this->options->tenantIds);
        } elseif ($this->options->tenantFilter === TenantFilterEnum::PROVIDED) {
            $request->setTenantIds($this->client->configuration()->defaultJobTenantIds());
        }
        // Always sent, also when PROVIDED: the spec default only applies when the field
        // is sent, and unset optional fields are omitted from the body (issue #53).
        $request->setTenantFilter($this->options->tenantFilter);
        if ($this->options->withLease !== null) {
            $request->setWithLease($this->options->withLease);
        }

        try {
            [$result, $httpStatus, $headers] = $this->jobApi()->activateJobsWithHttpInfo($request);
        } catch (ApiException $exception) {
            $this->activationFailed = true;
            $this->observeActivation($exception->getCode());

            throw $exception;
        }
        $this->observeActivation($httpStatus);
        if ($result instanceof ProblemDetail || $httpStatus < 200 || $httpStatus > 299) {
            // The HTTP status is authoritative: a problem body may omit `status`.
            $title = $result instanceof ProblemDetail ? $result->offsetGet('title') : null;
            $detail = $result instanceof ProblemDetail ? $result->offsetGet('detail') : null;
            $exception = new ApiException(
                sprintf(
                    '[%d] Job activation failed (%s: %s)',
                    $httpStatus,
                    is_string($title) ? $title : 'unknown',
                    is_string($detail) ? $detail : 'no detail',
                ),
                $httpStatus,
                $headers,
            );
            $exception->setResponseObject($result);
            $this->activationFailed = true;
            throw $exception;
        }

        return array_values($result->getJobs());
    }

    /**
     * Feed an activation's HTTP status to the AIMD limit: backpressure (429, 503) lowers
     * it, a success counts toward recovery, anything else leaves it alone.
     */
    private function observeActivation(int $status): void
    {
        if (Retry::isBackpressureStatus($status)) {
            $this->backpressure = $this->backpressure->onBackpressure();
        } elseif ($status >= 200 && $status <= 299) {
            $this->backpressure = $this->backpressure->onHealthy();
        }
    }

    /**
     * Dispatch a job in this process and release its slot whatever the outcome.
     *
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    private function dispatchAndRelease(callable|JobHandler $handler, ActivatedJobResult $job, int $reserved): void
    {
        try {
            $this->dispatch($handler, $job);
        } catch (ApiException $exception) {
            if (!$this->absorbCommandErrors) {
                throw $exception;
            }
            // A job command failed (e.g. a 404: the job is gone). Settle this job and
            // carry on with the rest of the batch so its jobs are not left locked
            // until their activation timeout (issue #267).
            $message = sprintf('Job command failed (%s); the worker keeps polling', self::failureMessage($exception));
            $exception->getCode() === 404 ? $this->debug($message) : $this->warn($message);
        } finally {
            [, $this->slots] = $this->slots->release($reserved);
        }
    }

    /**
     * Dispatch a single job to the handler, turning a throwing handler into a job
     * failure rather than letting it escape the worker.
     *
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    private function dispatch(callable|JobHandler $handler, ActivatedJobResult $job, ?CamundaClient $client = null): void
    {
        $client ??= $this->client;
        /** @var JobApi $jobApi */
        $jobApi = $client->api(JobApi::class);
        $action = new JobActionClient($jobApi, $job, $client, $this->retryPolicy);
        $jobKey = (string) $job->getJobKey();
        JobActionClient::beginDispatch();

        try {
            $this->dispatchTracked($handler, $job, $action, $jobKey);
        } finally {
            JobActionClient::endDispatch();
        }
    }

    /**
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    private function dispatchTracked(callable|JobHandler $handler, ActivatedJobResult $job, JobActionClient $action, string $jobKey): void
    {
        try {
            $result = $handler instanceof JobHandler
                ? $handler->handle($job, $action)
                : $handler($job, $action);
        } catch (\Throwable $throwable) {
            if ($action->hasInterruptedAction()
                && $this->absorbJobCommandFailure($action->interruptedActionFailure() ?? $throwable, $job, $action)) {
                // Classify the command's own failure, not what the handler rethrew: a
                // handler that wraps a caught 504 must not abort the batch.
                $this->debug(sprintf('Job %s: handler threw after sending a terminal command; skipping automatic failJob', $jobKey));

                return;
            }
            if ($action->hasInterruptedAction()) {
                // The handler asked for a terminal action and the request for it
                // failed. Substituting our own failure would discard the retries,
                // back-off and message it asked for and hide the transport error, so
                // this keeps propagating as it always has.
                throw $throwable;
            }
            // A command for this job that the handler sent through another action client
            // (e.g. `client()->jobActions($job)`) failed: it is a job-command failure of
            // this job, never a reason for a follow-up failJob. Commands for other jobs
            // fall through to the handler-failure path.
            $other = JobActionClient::failedCommandFor($jobKey);
            if ($other !== null) {
                if ($this->absorbJobCommandFailure($other['failure'], $job, null, $other['command'])) {
                    $this->debug(sprintf('Job %s: handler threw after sending a terminal command; skipping automatic failJob', $jobKey));

                    return;
                }

                throw $throwable;
            }

            // Issue #109: an uncaught handler exception used to propagate out of the
            // dispatch loop, leaving the job leased until `timeoutMs`, dropping the
            // rest of the batch and stopping `run()`. Mirror the JS SDK instead: fail
            // the job unless the handler already took a terminal action, then carry on
            // with the batch and keep polling. The message carries the exception class
            // and message only — never the stack trace, which can hold unrelated data.
            if (!$action->wasHandled() && !JobActionClient::wasHandledFor($jobKey)
                && JobActionClient::commandSentFor($jobKey)) {
                // The handler sent a job command for this job itself (e.g. a direct
                // `client()->completeJob(...)`) and then threw; whatever that command's
                // outcome, a follow-up failJob would replay or replace it.
                $this->warn(sprintf(
                    'Job %s: handler threw after sending a job command (%s); not sending failJob',
                    $jobKey,
                    self::failureMessage($throwable),
                ));
                $this->debug(sprintf('Job %s: handler threw after sending a terminal command; skipping automatic failJob', $jobKey));

                return;
            }
            if ($action->wasHandled() || JobActionClient::wasHandledFor($jobKey)) {
                // Issue #204: the handler already sent a terminal command for this job
                // (complete, fail or throw error); a failJob would replay or replace it.
                $this->debug(sprintf('Job %s: handler threw after sending a terminal command; skipping automatic failJob', $jobKey));

                return;
            }
            try {
                if ($throwable instanceof JobBpmnErrorException) {
                    // Issue #233: a typed BPMN error carries its code, message and variables.
                    $action->errorWith($throwable->toRequest());
                } elseif ($throwable instanceof JobFailureException) {
                    // Issue #233: a typed failure carries retries, back-off and variables.
                    $action->failWith($throwable->toRequest($job->getRetries()));
                } else {
                    // The kernel decides the retries of a raised handler: `retries - 1`, floored at 0.
                    $decision = HandlerDecision::decide('raised', jobRetries: max(0, $job->getRetries()));
                    $action->fail(
                        retries: $decision->retries,
                        errorMessage: self::failureMessage($throwable),
                    );
                }
            } catch (\Throwable $failure) {
                if (!$this->absorbJobCommandFailure($failure, $job, $action)) {
                    throw $failure;
                }
            }

            return;
        }

        if (!$action->wasHandled() && $action->hasInterruptedAction()) {
            // The handler asked for a terminal action, caught its failure and returned.
            // That action's outcome may be unknown (e.g. a 504), so auto-completing would
            // replay or replace it. Leave the job to the lease timeout instead.
            $failure = $action->interruptedActionFailure();
            if ($failure instanceof ApiException && !$failure instanceof RetryExhaustedException
                && \in_array($failure->getCode(), [404, 409], true)) {
                $this->warn(sprintf('Job %s: job not found or no longer actionable (HTTP %d: already completed, failed or timed out)', (string) $job->getJobKey(), $failure->getCode()));
                if ($this->absorbCommandErrors) {
                    ++$this->jobCommandRejections;
                }
                $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

                return;
            }
            $this->warn(sprintf(
                'Job %s: handler returned after its job command failed; not auto-completing (the job may have completed, otherwise it will time out and be re-activated)',
                (string) $job->getJobKey(),
            ));
            $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

            return;
        }

        if (!$action->wasHandled() && JobActionClient::failedCommandFor($jobKey) !== null) {
            // The handler sent a command for this job through another action client and it
            // failed; auto-completing would replay or replace it.
            $this->warn(sprintf(
                'Job %s: handler returned after its job command failed; not auto-completing (the job may have completed, otherwise it will time out and be re-activated)',
                $jobKey,
            ));
            $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

            return;
        }

        if (!$action->wasHandled() && JobActionClient::wasHandledFor($jobKey)) {
            // The handler already completed, failed or threw an error for this job through
            // another action client (e.g. `client()->jobActions($job)`); a second terminal
            // action would 404 or replace it.
            $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

            return;
        }

        if (!$action->wasHandled() && JobActionClient::commandSentFor($jobKey)) {
            // The handler sent a job command for this job itself, e.g. a direct
            // `client()->completeJob(...)`; whatever its outcome, a second terminal
            // command would replay or replace it.
            $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

            return;
        }

        if ($action->wasHandled()) {
            // Issue #204: the handler completed, failed or threw an error itself.
            $this->debug(sprintf('Job %s: handler already sent a terminal command; skipping automatic complete', $jobKey));

            return;
        }

        if ($this->options->autoComplete) {
            try {
                if ($result instanceof JobCompletionRequest) {
                    // Issue #233: a handler may return the full completion request
                    // (variables, result, businessId).
                    $action->completeWith($result);
                } else {
                    $action->complete(\is_array($result) ? $result : []);
                }
            } catch (\Throwable $failure) {
                if (!$this->absorbJobCommandFailure($failure, $job, $action)) {
                    throw $failure;
                }
            }
        }
    }

    /**
     * Handle a failed job command (complete, fail, throw error) whose failure must not stop
     * the worker (issues #193, #198), and report whether it was absorbed. A job command's
     * failure never leads to a `failJob` for that job.
     *
     * - `404` / `409`: the job is gone or no longer actionable (already completed, failed or
     *   timed out). Logged as a warning without a stack trace and counted in
     *   {@see jobCommandRejections()}; absorbed inside `run()`, propagated from `pollOnce()`.
     * - Unknown outcome (`500`, `502`, `504`, or no response after the request may have been
     *   sent), after any retries the policy allows: logged once as a warning; if the command
     *   was not applied, the job's lease timeout re-activates it.
     * - Retries exhausted on a not-applied failure (`429`, `503`, refused connection): the
     *   engine is unreachable, so a `failJob` would fail too. Logged once as a warning.
     */
    private function absorbJobCommandFailure(
        \Throwable $failure,
        ActivatedJobResult $job,
        ?JobActionClient $action = null,
        ?string $command = null,
    ): bool {
        if (!$failure instanceof ApiException) {
            return false;
        }
        $status = $failure->getCode();
        $key = (string) $job->getJobKey();
        $command = $action?->lastCommand() ?? $command ?? 'job command';
        $attempts = $failure instanceof RetryExhaustedException
            ? max($failure->getAttempts(), $action?->lastAttempts() ?? 1)
            : max(1, $action?->lastAttempts() ?? 1);
        if ($failure instanceof RetryExhaustedException || JobActionClient::isUnknownOutcome($failure)) {
            $this->warn(sprintf(
                'Job %s: %s outcome unknown after %d attempt%s (%s); the job may have completed, otherwise it will time out and be re-activated',
                $key,
                $command,
                $attempts,
                $attempts === 1 ? '' : 's',
                $status === 0 ? 'no response' : 'HTTP ' . $status,
            ));

            return true;
        }
        if ($status === 404 || $status === 409) {
            // Reported as a failed action; it propagates only from pollOnce() (run() absorbs it).
            $this->warn(sprintf(
                $status === 404
                    ? 'Job %s: job not found (already completed, failed or timed out)'
                    : 'Job %s: %s rejected with HTTP 409 (the job was already completed, failed or timed out)',
                $key,
                $command,
            ));

            // Inside run() a 404 or 409 is absorbed even when the handler wrapped it, so
            // the rest of the batch is still dispatched (issue #267). pollOnce() still
            // propagates it, as before.
            if ($this->absorbCommandErrors) {
                ++$this->jobCommandRejections;

                return true;
            }

            return false;
        }

        return false;
    }

    private function debug(string $message): void
    {
        $this->options->logger?->debug($message);
    }

    private function warn(string $message): void
    {
        if ($this->options->logger !== null) {
            $this->options->logger->warning($message);
        } else {
            error_log('[camunda job worker] ' . $message);
        }
    }

    /**
     * The message reported to the broker for a job whose handler threw.
     *
     * Carries the exception class and message only — never the stack trace, which can
     * hold unrelated data. The text is forced to valid UTF-8 first: a handler is free
     * to throw with a message built from binary data, and the fail request is JSON, so
     * an unencodable message would throw out of the catch block above and re-create the
     * very defect this guards against.
     */
    private static function failureMessage(\Throwable $throwable): string
    {
        return mb_convert_encoding($throwable::class . ': ' . $throwable->getMessage(), 'UTF-8', 'UTF-8');
    }

    /**
     * Process one job in a forked child and end the child (issue #187).
     *
     * The child builds its own client, so its requests never travel over the keep-alive
     * connection it inherited from the parent. It then ends without running destructors: the
     * inherited curl handles belong to the parent, and cleaning them up in the child can
     * deadlock (curl's resolver thread pool does not exist after a fork).
     *
     * @param callable(ActivatedJobResult, JobActionClient): (array<string,mixed>|JobCompletionRequest|null|void)|JobHandler $handler
     */
    private function runChild(callable|JobHandler $handler, ActivatedJobResult $job): never
    {
        $status = 0;
        try {
            $this->dispatch($handler, $job, $this->client->forChildProcess());
        } catch (\Throwable $throwable) {
            // Nothing crosses the process boundary; report and end the child.
            $status = 1;
            try {
                fwrite(\STDERR, sprintf(
                    "Job %s: %s\n",
                    (string) $job->getJobKey(),
                    self::failureMessage($throwable),
                ));
            } catch (\Throwable) {
                // Reporting failed (e.g. closed STDERR); the child must still end.
            }
        } finally {
            // Always end the child here: it must never return into the parent's loop.
            self::terminateChild($status);
        }
    }

    /**
     * Flush and close every output buffer. Stops at a buffer that cannot be
     * removed (ob_end_flush() fails without lowering the level), flushing it
     * if it allows that, so the loop always terminates.
     *
     * @internal
     */
    public static function drainOutputBuffers(): void
    {
        while (ob_get_level() > 0) {
            $status = ob_get_status();
            $flags = \is_int($status['flags'] ?? null) ? $status['flags'] : 0;
            if (0 === ($flags & \PHP_OUTPUT_HANDLER_REMOVABLE)) {
                // Checking flags first avoids notices that error handlers may
                // turn into exceptions, and a double callback invocation.
                if (0 !== ($flags & \PHP_OUTPUT_HANDLER_FLUSHABLE)) {
                    ob_flush();
                }
                break;
            }
            $level = ob_get_level();
            if (!@ob_end_flush() || ob_get_level() >= $level) {
                break;
            }
        }
    }

    /**
     * @internal
     */
    public static function terminateChild(int $status): never
    {
        try {
            self::drainOutputBuffers();
            $remaining = ob_get_level();
            if ($remaining > 0) {
                // A non-removable buffer stopped the drain; whatever it and the
                // buffers below it hold is lost when the child is killed. Say so.
                fwrite(\STDERR, \sprintf(
                    "[camunda job worker] forked child exiting with %d output buffer(s) that could not be removed; their content is discarded\n",
                    $remaining,
                ));
            }
            fflush(\STDOUT);
            fflush(\STDERR);
        } catch (\Throwable) {
            // An output handler threw; termination must still happen.
            $status = 1;
        } finally {
            if (\function_exists('posix_kill') && \function_exists('posix_getpid')) {
                // SIGKILL skips shutdown functions and destructors, which is the point.
                posix_kill(posix_getpid(), \SIGKILL);
            }
            // Without ext-posix this is the best plain PHP offers.
            exit($status);
        }
    }

    private function reap(int $count, int $reserved): void
    {
        for ($i = 0; $i < $count; ++$i) {
            pcntl_wait($status);
        }
        [, $this->slots] = $this->slots->release($reserved);
    }

    private function jobApi(): JobApi
    {
        /** @var JobApi */
        return $this->client->api(JobApi::class);
    }
}
