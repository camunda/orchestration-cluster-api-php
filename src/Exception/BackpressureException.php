<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Exception;

use Camunda\Orchestration\Api\ApiException;

/**
 * Thrown when an initiating call (`createProcessInstance`, `deployResource`,
 * `publishMessage`, `broadcastSignal`) is rejected with HTTP 429 or 503: the cluster
 * is applying backpressure and did not apply the command.
 *
 * By default initiating calls fail fast: the request is sent once and this exception is
 * raised, so the SDK never queues work on the producer path. The caller decides whether
 * and when to try again. With `CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE=on` the SDK
 * retries with the ordinary HTTP retry backoff and budget first, and raises this
 * exception only when the budget is spent.
 *
 * It is distinct from {@see RetryExhaustedException} (ordinary calls that used up their
 * retries) and from terminal or outcome-unknown errors. It is an {@see ApiException}, so
 * {@see ApiException::getCode()} is the HTTP status of the final attempt and the response
 * headers and body are those of the final response.
 */
final class BackpressureException extends ApiException
{
    /**
     * @param string[][]|null $responseHeaders
     */
    public function __construct(
        string $message,
        int $code,
        private readonly int $attempts,
        ?array $responseHeaders = [],
        \stdClass|string|null $responseBody = null,
    ) {
        parent::__construct($message, $code, $responseHeaders, $responseBody);
    }

    /** Total number of requests sent, including the first. */
    public function getAttempts(): int
    {
        return $this->attempts;
    }
}
