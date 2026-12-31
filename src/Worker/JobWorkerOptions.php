<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Api\Model\TenantFilterEnum;
use Camunda\Orchestration\Config\UnfencedFailAndError;
use Psr\Log\LoggerInterface;

/**
 * Immutable configuration for a {@see JobWorker}.
 */
final class JobWorkerOptions
{
    /**
     * @param string $type The job type to activate (BPMN task definition type).
     * @param int $maxJobs Maximum number of jobs to hold/activate per poll.
     * @param int $timeoutMs Job activation lease timeout in milliseconds.
     * @param int $requestTimeoutMs Long-poll request timeout in milliseconds.
     * @param list<string> $fetchVariables Restrict fetched variables (empty = all).
     * @param bool $autoComplete Auto-complete jobs when the handler returns without acting.
     * @param int $pollIntervalMs Delay between polls when the previous poll returned no jobs.
     * @param bool $forked Fork a child process per job (requires ext-pcntl).
     * @param string|null $workerName Worker name reported to the broker.
     * @param list<string> $tenantIds Tenants to activate jobs for (empty = the client's default
     *        tenants, or none with `TenantFilterEnum::ASSIGNED`).
     * @param LoggerInterface|null $logger Receives worker warnings, e.g. a job command whose
     *        outcome is unknown (default: PHP's `error_log()`).
     * @param bool|null $withLease Activate jobs with a lease (`withLease`), so every job command
     *        carries the job's lease token and a retry cannot act on another activation. Null
     *        leaves it to the server default (no lease).
     * @param UnfencedFailAndError|null $unfencedFailAndError Retry of `failJob`/`throwError`
     *        without a lease token after an unknown outcome; overrides the client setting
     *        (`CAMUNDA_JOB_COMMAND_RETRY_UNFENCED`) for this worker.
     * @param int|null $leaseMarginMs Margin before the job deadline at which `within-lease`
     *        retries stop; overrides `CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS`.
     * @param TenantFilterEnum $tenantFilter `PROVIDED` activates jobs for `$tenantIds`; `ASSIGNED`
     *        activates jobs for every tenant assigned to the authenticated principal, whatever
     *        `$tenantIds` holds.
     */
    public function __construct(
        public readonly string $type,
        public readonly int $maxJobs = 32,
        public readonly int $timeoutMs = 60000,
        public readonly int $requestTimeoutMs = 10000,
        public readonly array $fetchVariables = [],
        public readonly bool $autoComplete = true,
        public readonly int $pollIntervalMs = 250,
        public readonly bool $forked = false,
        public readonly ?string $workerName = null,
        public readonly array $tenantIds = [],
        public readonly ?LoggerInterface $logger = null,
        public readonly ?bool $withLease = null,
        public readonly ?UnfencedFailAndError $unfencedFailAndError = null,
        public readonly ?int $leaseMarginMs = null,
        public readonly TenantFilterEnum $tenantFilter = TenantFilterEnum::PROVIDED,
    ) {
    }
}
