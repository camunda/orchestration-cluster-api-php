<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Api\Api\JobApi;
use Camunda\Orchestration\Api\ApiException;
use Camunda\Orchestration\Api\Model\ActivatedJobResult;
use Camunda\Orchestration\Api\Model\JobCompletionRequest;
use Camunda\Orchestration\Api\Model\JobErrorRequest;
use Camunda\Orchestration\Api\Model\JobFailRequest;
use Camunda\Orchestration\CamundaClient;
<<<<<<< HEAD
use Camunda\Orchestration\Exception\AuthenticationException;
=======
use Camunda\Orchestration\Exception\RetryExhaustedException;
use Camunda\Orchestration\Http\JobCommandRetryScope;
>>>>>>> fabc482 (feat(worker): fence job commands with the lease token; retry by lease (#199))

/**
 * The action surface handed to a job handler: complete, fail, or raise a BPMN error
 * for the job currently being processed.
 *
 * Exactly one terminal action should be taken per job. Once an action is taken the
 * worker will not auto-complete.
 *
 * When the job was activated with a lease, every command carries its `jobLeaseToken`.
 * A command whose outcome is unknown (504, 502, 500, timeout, connection reset after
 * send) is sent again as {@see JobCommandRetryPolicy} allows (issue #198). On such a
 * retry, `404` (the first attempt landed, or the job is gone) and, for a leased command,
 * `409` (the job was re-activated) count as done.
 */
final class JobActionClient
{
    private bool $handled = false;

    /** True while a terminal-action request is in flight; still true if it threw. */
    private bool $actionInFlight = false;

    /** The exception the interrupted terminal-action request threw, if any. */
    private ?\Throwable $actionFailure = null;

    /** @var 'completeJob'|'failJob'|'throwError'|null */
    private ?string $lastCommand = null;

    private int $lastAttempts = 0;

    /**
     * The job commands that failed in this process since the last reset, by job key and
     * by any action client: lets the worker recognise a failure of a command the handler
     * sent for the same job through another action client (e.g.
     * `client()->jobActions($job)`), even when a command for another job failed later.
     *
     * @var array<string, array{jobKey: string, command: string, failure: \Throwable}>
     */
    private static array $failedCommands = [];

    /**
     * Job keys whose terminal action succeeded since the last reset, by any action client.
     *
     * @var array<string, true>
     */
    private static array $handledJobs = [];

    /**
     * Job keys for which a job command was sent since the last reset, by any action client
     * or by a direct API call, whatever its outcome.
     *
     * @var array<string, true>
     */
    private static array $sentJobs = [];

    /** Number of worker dispatches in progress; outcomes are only recorded inside one. */
    private static int $dispatchDepth = 0;

    /**
     * The records of the enclosing dispatches, saved when a nested dispatch starts and
     * restored when it ends, so each dispatch (activation) sees only its own records.
     *
     * @var list<array{0: array<string, array{jobKey: string, command: string, failure: \Throwable}>, 1: array<string, true>, 2: array<string, true>}>
     */
    private static array $outerRecords = [];

    private readonly JobCommandRetryPolicy $retryPolicy;

    /**
     * @param JobCommandRetryPolicy|null $retryPolicy Retry of unknown outcomes; defaults to
     *        the client's configuration, or the built-in defaults without a client.
     */
    public function __construct(
        private readonly JobApi $jobApi,
        private readonly ActivatedJobResult $job,
        private readonly ?CamundaClient $client = null,
        ?JobCommandRetryPolicy $retryPolicy = null,
    ) {
        $this->retryPolicy = $retryPolicy ?? ($client !== null
            ? JobCommandRetryPolicy::fromConfiguration($client->configuration())
            : new JobCommandRetryPolicy());
    }

    /**
     * The client the worker uses for this job, for any further API calls the handler makes.
     *
     * In forked mode this is a client with its own HTTP connections, built in the child
     * process. Use it rather than a `CamundaClient` captured from the parent: the parent's
     * connections must not be shared between processes (issue #187).
     *
     * @throws \LogicException When this action client was built without one.
     */
    public function client(): CamundaClient
    {
        if ($this->client === null) {
            throw new \LogicException('This JobActionClient was created without a CamundaClient.');
        }

        return $this->client;
    }

    /**
     * Successfully complete the job, optionally setting process variables.
     *
     * @param array<string, mixed> $variables
     */
    public function complete(array $variables = []): void
    {
        $request = new JobCompletionRequest();
        if ($variables !== []) {
            $request->setVariables($variables);
        }
<<<<<<< HEAD
        $this->send(static fn (JobApi $api, string $key) => $api->completeJob($key, $request));
=======
        if ($this->job->getJobLeaseToken() !== null) {
            $request->setJobLeaseToken($this->job->getJobLeaseToken());
        }
        $this->send('completeJob', fn () => $this->jobApi->completeJob($this->jobKey(), $request));
>>>>>>> fabc482 (feat(worker): fence job commands with the lease token; retry by lease (#199))
    }

    /**
     * Fail the job, scheduling a retry when $retries > 0.
     *
     * @param array<string, mixed> $variables
     */
    public function fail(int $retries = 0, string $errorMessage = '', int $retryBackOffMs = 0, array $variables = []): void
    {
        $request = new JobFailRequest();
        $request->setRetries($retries);
        if ($errorMessage !== '') {
            $request->setErrorMessage($errorMessage);
        }
        if ($retryBackOffMs > 0) {
            $request->setRetryBackOff($retryBackOffMs);
        }
        if ($variables !== []) {
            $request->setVariables($variables);
        }
<<<<<<< HEAD
        $this->send(static fn (JobApi $api, string $key) => $api->failJob($key, $request));
=======
        if ($this->job->getJobLeaseToken() !== null) {
            $request->setJobLeaseToken($this->job->getJobLeaseToken());
        }
        $this->send('failJob', fn () => $this->jobApi->failJob($this->jobKey(), $request));
>>>>>>> fabc482 (feat(worker): fence job commands with the lease token; retry by lease (#199))
    }

    /**
     * Raise a BPMN error to be caught by an error boundary event.
     *
     * @param array<string, mixed> $variables
     */
    public function error(string $errorCode, string $errorMessage = '', array $variables = []): void
    {
        $request = new JobErrorRequest();
        $request->setErrorCode($errorCode);
        if ($errorMessage !== '') {
            $request->setErrorMessage($errorMessage);
        }
        if ($variables !== []) {
            $request->setVariables($variables);
        }
<<<<<<< HEAD
        $this->send(static fn (JobApi $api, string $key) => $api->throwJobError($key, $request));
=======
        if ($this->job->getJobLeaseToken() !== null) {
            $request->setJobLeaseToken($this->job->getJobLeaseToken());
        }
        $this->send('throwError', fn () => $this->jobApi->throwJobError($this->jobKey(), $request));
>>>>>>> fabc482 (feat(worker): fence job commands with the lease token; retry by lease (#199))
    }

    public function wasHandled(): bool
    {
        return $this->handled;
    }

    /**
     * Whether a terminal action was started and did not come back.
     *
     * The worker uses this to tell "the handler's own code threw" from "the handler
     * asked for a terminal action and the request for it failed". Substituting its own
     * failure for the second case would discard the retries, back-off and message the
     * handler asked for, and swallow the transport error.
     */
    public function hasInterruptedAction(): bool
    {
        return $this->actionInFlight;
    }

    /**
     * The exception thrown by the interrupted terminal-action request, if any.
     *
     * The worker classifies this rather than whatever the handler rethrew, so a handler
     * that wraps the failure (e.g. in a RuntimeException) is treated the same way.
     *
     * @internal
     */
    public function interruptedActionFailure(): ?\Throwable
    {
        return $this->actionInFlight ? $this->actionFailure : null;
    }

    /**
<<<<<<< HEAD
     * Send a terminal-action request, recording whether it was interrupted.
     *
     * The flag is set only while the request is on the wire. Anything thrown while the
     * generated client builds the request — an `InvalidArgumentException` for variables
     * that cannot be JSON-encoded, or any other `Throwable` escaping serialization
     * (e.g. a lazy value that throws mid-encode) — is a local data problem raised
     * before anything was sent, not an interrupted request. It therefore never leaves
     * the flag set: the worker turns it into a normal job failure instead of leaving
     * the job leased.
     *
     * An `ApiException` is different: the generated client raises it for the HTTP
     * exchange itself (a non-2xx response, or a request/connect failure it wraps), so
     * the request did go out and its outcome is unknown. The flag stays set and the
     * worker keeps propagating it rather than substituting its own failure.
     *
     * An `AuthenticationException` is interrupted the same way: the auth middleware
     * raises it while the request is on the wire when an OAuth token refresh fails, so
     * the action never completed. Clearing the flag would let the worker substitute a
     * `fail(retries - 1)` that consumes a retry or creates an incident, hiding the
     * authentication failure — so it is preserved alongside `ApiException`.
     *
     * @param \Closure(JobApi, string): mixed $request
     */
    private function send(\Closure $request): void
    {
        $this->actionInFlight = true;
        $this->actionFailure = null;
        try {
            $request($this->jobApi, $this->jobKey());
        } catch (ApiException|AuthenticationException $interrupted) {
            $this->actionFailure = $interrupted;

            throw $interrupted;
        } catch (\Throwable $throwable) {
            $this->actionInFlight = false;

            throw $throwable;
=======
     * The command of the last terminal action (`completeJob`, `failJob`, `throwError`).
     *
     * @internal
     */
    public function lastCommand(): ?string
    {
        return $this->lastCommand;
    }

    /**
     * How many requests the last terminal action sent, including HTTP-layer retries of
     * not-applied failures.
     *
     * @internal
     */
    public function lastAttempts(): int
    {
        return $this->lastAttempts;
    }

    /**
     * Forget the recorded job command outcomes; the worker calls this before each handler.
     *
     * @internal
     */
    public static function resetFailedCommand(): void
    {
        self::$failedCommands = [];
        self::$handledJobs = [];
        self::$sentJobs = [];
    }

    /**
     * Start recording job command outcomes for a worker dispatch, from a clean record.
     * A nested dispatch (a handler polling another worker) saves the outer dispatch's
     * records and gets its own, so a reactivation of the same job key starts fresh;
     * `endDispatch()` restores the outer records.
     *
     * @internal
     */
    public static function beginDispatch(): void
    {
        if (self::$dispatchDepth > 0) {
            self::$outerRecords[] = [self::$failedCommands, self::$handledJobs, self::$sentJobs];
        }
        self::resetFailedCommand();
        ++self::$dispatchDepth;
    }

    /**
     * Stop recording job command outcomes for a dispatch: restores the enclosing
     * dispatch's records, or clears them when no dispatch remains, so standalone
     * `jobActions()` use outside a worker never accumulates process-wide state.
     *
     * @internal
     */
    public static function endDispatch(): void
    {
        self::$dispatchDepth = max(0, self::$dispatchDepth - 1);
        $outer = self::$dispatchDepth > 0 ? array_pop(self::$outerRecords) : null;
        if ($outer === null) {
            self::$outerRecords = [];
            self::resetFailedCommand();

            return;
        }
        [self::$failedCommands, self::$handledJobs, self::$sentJobs] = $outer;
    }

    /**
     * Record that a job command for `$jobKey` is about to be sent (only inside a dispatch).
     *
     * @internal
     */
    public static function recordCommandSent(string $jobKey): void
    {
        if (self::$dispatchDepth > 0) {
            self::$sentJobs[$jobKey] = true;
        }
    }

    /**
     * Whether a job command for `$jobKey` was sent since the last reset, by any action
     * client or a direct API call, whatever its outcome (applied, failed or unknown).
     *
     * @internal
     */
    public static function commandSentFor(string $jobKey): bool
    {
        return isset(self::$sentJobs[$jobKey]);
    }

    /**
     * Whether a terminal action for `$jobKey` succeeded since the last reset, through any
     * action client.
     *
     * @internal
     */
    public static function wasHandledFor(string $jobKey): bool
    {
        return isset(self::$handledJobs[$jobKey]);
    }

    /**
     * The job command for `$jobKey` that failed since the last reset, if any, with its
     * operation and failure.
     *
     * @return array{jobKey: string, command: string, failure: \Throwable}|null
     *
     * @internal
     */
    public static function failedCommandFor(string $jobKey): ?array
    {
        return self::$failedCommands[$jobKey] ?? null;
    }

    /**
     * @param 'completeJob'|'failJob'|'throwError' $command
     * @param callable(): mixed $request
     */
    private function send(string $command, callable $request): void
    {
        $this->actionInFlight = true;
        $this->actionFailure = null;
        $this->lastCommand = $command;
        $fenced = $this->job->getJobLeaseToken() !== null;
        // One budget and lease cutoff for this command across both retry layers: the HTTP
        // layer's resends of not-applied failures and the resends below after an unknown
        // outcome.
        $scope = $this->retryPolicy->scope($command, $fenced, $this->deadline());
        $this->lastAttempts = 0;
        self::recordCommandSent($this->jobKey());
        while (true) {
            $before = $scope->sent();
            try {
                $scope->run($request);
                $this->countUnscopedSend($scope, $before);
                $this->lastAttempts = $scope->sent();
                break;
            } catch (\Throwable $failure) {
                $this->countUnscopedSend($scope, $before);
                $this->lastAttempts = $scope->sent();
                // Any earlier request, at either layer, makes this a retry.
                if ($scope->sent() > 1 && $this->retryLanded($failure, $command, $fenced)) {
                    break;
                }
                $delay = null;
                if (self::isUnknownOutcome($failure)) {
                    $scope->markOutcomeUnknown();
                    $delay = $this->retryPolicy->nextDelayMs($command, $fenced, $this->deadline(), max(1, $scope->sent()));
                }
                if ($delay === null || !$scope->waitAndMaySend($delay)) {
                    $this->actionFailure = $failure;
                    if (self::$dispatchDepth > 0) {
                        self::$failedCommands[$this->jobKey()] = ['jobKey' => $this->jobKey(), 'command' => $command, 'failure' => $failure];
                    }

                    throw $failure;
                }
            }
>>>>>>> fabc482 (feat(worker): fence job commands with the lease token; retry by lease (#199))
        }
        $this->actionInFlight = false;
        $this->handled = true;
        if (self::$dispatchDepth > 0) {
            unset(self::$failedCommands[$this->jobKey()]);
            self::$handledJobs[$this->jobKey()] = true;
        }
    }

    /**
     * Count the request just sent when no {@see \Camunda\Orchestration\Http\RetryMiddleware}
     * counted it (a custom HTTP client without it), so the budget and the retry
     * classification still see every attempt; requests the middleware counted are not
     * counted twice.
     */
    private function countUnscopedSend(JobCommandRetryScope $scope, int $before): void
    {
        if ($scope->sent() === $before) {
            $scope->recordSend();
        }
    }

    /**
     * Whether a retry's failure means the command is done: `404` (the first attempt landed,
     * or the job is gone), or `409` on a leased command (the job was re-activated).
     */
    private function retryLanded(\Throwable $failure, string $command, bool $fenced): bool
    {
        if (!$failure instanceof ApiException || $failure instanceof RetryExhaustedException) {
            return false;
        }
        $logger = $this->retryPolicy->logger;
        if ($failure->getCode() === 404) {
            $logger?->debug(sprintf('Job %s: %s retry got 404; the first attempt landed or the job is gone', $this->jobKey(), $command));

            return true;
        }
        if ($fenced && $failure->getCode() === 409) {
            $logger?->info(sprintf('Job %s: %s retry got 409; the job was re-activated (stale lease token)', $this->jobKey(), $command));

            return true;
        }

        return false;
    }

    /**
     * An outcome that leaves open whether the command was applied: `500`, `502`, `504`,
     * or no response after the request may have been sent. Not-applied failures (429,
     * 503, refused connection) are retried by the HTTP layer and surface as exhausted.
     *
     * @internal
     */
    public static function isUnknownOutcome(\Throwable $failure): bool
    {
        return $failure instanceof ApiException
            && !$failure instanceof RetryExhaustedException
            && \in_array($failure->getCode(), [0, 500, 502, 504], true);
    }

    private function deadline(): int
    {
        try {
            return $this->job->getDeadline();
        } catch (\Throwable) {
            return 0;
        }
    }

    private function jobKey(): string
    {
        return (string) $this->job->getJobKey();
    }
}
