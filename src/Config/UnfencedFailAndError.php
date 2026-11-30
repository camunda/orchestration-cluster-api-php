<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Config;

/**
 * Whether `failJob` / `throwError` commands **without** a job lease token are retried
 * after an unknown outcome (504, timeout, connection reset after send). Issue #198.
 *
 * Commands that carry a lease token are always retried after an unknown outcome: the
 * token makes a retry idempotent. `completeJob` is always retried as well.
 */
enum UnfencedFailAndError: string
{
    /** Never retry an unfenced fail/throwError after an unknown outcome (the default). */
    case Off = 'off';

    /**
     * Retry it, but only while this worker can still hold the job's lease: retries stop
     * at `deadline - leaseMarginMs`. After the deadline another worker may hold the job.
     */
    case WithinLease = 'within-lease';
}
