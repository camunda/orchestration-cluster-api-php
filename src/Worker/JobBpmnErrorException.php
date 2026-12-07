<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Worker;

use Camunda\Orchestration\Api\Model\JobErrorRequest;

/**
 * Throw from a job handler to raise a BPMN error, caught by an error boundary or error
 * event sub-process matching {@see $errorCode}.
 *
 * Carries every field of the `throwJobError` request: the error code, the error message
 * (the exception message) and the variables set at the catching event's scope. The worker
 * sends them as given and only adds the `jobLeaseToken`.
 */
class JobBpmnErrorException extends \RuntimeException
{
    /**
     * @param array<string, mixed> $variables
     */
    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        public readonly array $variables = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /** The `throwJobError` request this exception describes. */
    public function toRequest(): JobErrorRequest
    {
        $request = new JobErrorRequest();
        $request->setErrorCode($this->errorCode);
        if ($this->getMessage() !== '') {
            $request->setErrorMessage(mb_convert_encoding($this->getMessage(), 'UTF-8', 'UTF-8'));
        }
        if ($this->variables !== []) {
            $request->setVariables($this->variables);
        }

        return $request;
    }
}
