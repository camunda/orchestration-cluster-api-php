<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Api\Model\JobFailRequest;
use Camunda\Orchestration\Contract\HandlerDecision;

/**
 * Throw from a job handler to fail the job with explicit options.
 *
 * Any other exception fails the job with `retries - 1`, no back-off and no variables.
 * This one carries every field of the `failJob` request: the retries left, the retry
 * back-off, the variables and the error message (the exception message). The worker sends
 * them as given and only adds the `jobLeaseToken`.
 */
class JobFailureException extends \RuntimeException
{
    /**
     * @param int|null $retries Retries the job should have left; null means the job's
     *        current retries minus one.
     * @param int $retryBackOffMs Time before the job can be retried, in milliseconds.
     * @param array<string, mixed> $variables Variables set at the job's local scope.
     */
    public function __construct(
        string $message = '',
        public readonly ?int $retries = null,
        public readonly int $retryBackOffMs = 0,
        public readonly array $variables = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * The `failJob` request this exception describes.
     *
     * @param int $currentRetries The job's current retries, used when {@see $retries} is null.
     */
    public function toRequest(int $currentRetries): JobFailRequest
    {
        $request = new JobFailRequest();
        // An explicit count is sent as given (zero or negative raises an incident);
        // only a null count falls back to the kernel's `retries - 1` floored at 0.
        $request->setRetries($this->retries ?? HandlerDecision::decide(
            'returned',
            'fail',
            jobRetries: max(0, $currentRetries),
            askedRetries: -1,
        )->retries);
        if ($this->getMessage() !== '') {
            $request->setErrorMessage(mb_convert_encoding($this->getMessage(), 'UTF-8', 'UTF-8'));
        }
        if ($this->retryBackOffMs > 0) {
            $request->setRetryBackOff($this->retryBackOffMs);
        }
        if ($this->variables !== []) {
            $request->setVariables($this->variables);
        }

        return $request;
    }
}
