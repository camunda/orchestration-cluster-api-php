<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

use Camunda\Orchestration\Api\Model\ProblemDetail;
use Camunda\Orchestration\Api\ObjectSerializer;
use Camunda\Orchestration\Exception\BackpressureException;
use Camunda\Orchestration\Exception\RetryExhaustedException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\PumpStream;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Guzzle middleware that retries transient failures with exponential backoff and
 * full jitter. Defaults, option names and classification mirror the JS SDK.
 *
 * What is retried:
 *
 *  - HTTP 429, always.
 *  - HTTP 503 whose problem `title` is `RESOURCE_EXHAUSTED`, and HTTP 500 whose problem
 *    `title` or `detail` mentions `RESOURCE_EXHAUSTED` (broker backpressure). Other 500 and
 *    503 responses are returned to the caller after a single request.
 *  - Connection-level failures (no response received), for idempotent methods only
 *    (`GET`, `HEAD`, `PUT`, `DELETE`, `OPTIONS`). A transport failure on a `POST` may have
 *    happened after the broker accepted the command, so it is never replayed.
 *
 * Job commands (`POST …/jobs/{key}/completion`, `…/failure`, `…/error`) are not idempotent:
 * a command that was applied but whose response was lost gets `404` on a retry. They are
 * therefore retried only when the server says the command was **not** applied: HTTP 429,
 * any HTTP 503, or a connection failure before the request was sent (connection refused,
 * DNS, TLS handshake). A 500, 502, 504, read timeout or connection reset is never retried
 * for them (issue #193).
 *
 * Initiating calls (`POST /process-instances`, `/deployments`, `/messages/publication`,
 * `/signals/broadcast`) fail fast on backpressure: a 429 or 503 is sent once and raises
 * {@see BackpressureException}, so the SDK never queues work on the producer path
 * (Ada contract `initiate.fail-fast`). With `$retryInitiationBackpressure` on
 * (`CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE=on`, Ada `initiate.retry-backpressure`) a
 * 429 or 503 is retried with the ordinary backoff and budget, and a spent budget still
 * raises {@see BackpressureException}. Other responses are never retried for them.
 *
 * What is never retried: the job-activation long poll (`POST …/jobs/activation`; the worker
 * loop owns re-polling), requests whose body cannot be rewound, and everything else.
 *
 * Delay before attempt `n + 1` is `floor(random() * min(baseDelayMs * 2^(n-1), maxDelayMs))`.
 * A usable `Retry-After` header (delta-seconds or HTTP-date) raises that to at least the
 * server's value, bounded by {@see MAX_RETRY_AFTER_MS}. The wait is passed to the handler
 * through Guzzle's `delay` request option, so async requests do not block.
 *
 * While {@see \Camunda\Orchestration\Worker\JobActionClient} sends a job command, the
 * command's {@see JobCommandRetryScope} sets the attempt budget (shared with the action
 * client's retries of unknown outcomes) and the lease cutoff for unfenced fail/error.
 *
 * When every attempt fails the middleware throws {@see RetryExhaustedException}. With
 * `maxAttempts` of `1` it is a pass-through.
 */
final class RetryMiddleware
{
    /** Upper bound applied to a server-supplied `Retry-After`, in milliseconds. */
    public const MAX_RETRY_AFTER_MS = 60_000;

    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'PUT', 'DELETE', 'OPTIONS'];
    /** Initiating calls' resource paths, right after the API version segment (`/v2`). */
    private const INITIATING_CALL = '#/v\d+/(process-instances|deployments|messages/publication|signals/broadcast)$#';
    private const BACKPRESSURE_MARKER = 'RESOURCE_EXHAUSTED';
    private const MAX_CLASSIFIED_BODY_BYTES = 1_048_576;

    /**
     * curl error numbers raised before any request byte is sent: couldn't resolve proxy,
     * couldn't resolve host, couldn't connect, TLS handshake failure.
     */
    private const PRE_SEND_CURL_ERRORS = [5, 6, 7, 35];

    /** @var callable(): float */
    private $random;

    /**
     * @param int $maxAttempts Total attempts including the first (1 disables retry).
     * @param int $baseDelayMs Base of the exponential backoff.
     * @param int $maxDelayMs Cap of the exponential backoff.
     * @param (callable(): float)|null $random Source of jitter in [0, 1); injectable for tests.
     * @param bool $retryInitiationBackpressure Retry initiating calls on 429/503 (off: fail fast).
     */
    public function __construct(
        private readonly int $maxAttempts,
        private readonly int $baseDelayMs,
        private readonly int $maxDelayMs,
        ?callable $random = null,
        private readonly bool $retryInitiationBackpressure = false,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }
        if ($baseDelayMs < 0 || $maxDelayMs < 0) {
            throw new \InvalidArgumentException('Retry delays must not be negative.');
        }
        // Not `mt_rand()`: forked job workers inherit the parent's Mersenne Twister state and
        // would all draw the same jitter, retrying in lockstep. The CSPRNG is per-call.
        $this->random = $random ?? static fn (): float => random_int(0, 0x7FFFFFFF) / 0x80000000;
    }

    /**
     * @param callable(RequestInterface, array<int|string, mixed>): PromiseInterface $handler
     * @return callable(RequestInterface, array<int|string, mixed>): PromiseInterface
     */
    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler): PromiseInterface {
            $scope = self::isJobCommand($request) ? JobCommandRetryScope::active() : null;
            if ($scope !== null) {
                return $this->scopedAttempt($handler, $request, $options, $scope, self::bodyStart($request));
            }
            if (self::isInitiatingCall($request)) {
                return $this->initiatingAttempt($handler, $request, $options, 1, self::bodyStart($request));
            }
            if ($this->maxAttempts === 1 || self::isJobActivation($request)) {
                return $handler($request, $options);
            }

            return $this->attempt($handler, $request, $options, 1, self::bodyStart($request));
        };
    }

    /**
     * @param callable(RequestInterface, array<int|string, mixed>): PromiseInterface $handler
     * @param array<int|string, mixed> $options
     */
    private function attempt(
        callable $handler,
        RequestInterface $request,
        array $options,
        int $attempt,
        int $bodyStart,
    ): PromiseInterface {
        return $handler($request, $options)->then(
            function (ResponseInterface $response) use ($handler, $request, $options, $attempt, $bodyStart) {
                [$response, $retryable] = $this->classify($response, self::isJobCommand($request));
                if (!$retryable) {
                    return $response;
                }
                if ($attempt >= $this->maxAttempts) {
                    throw $this->exhaustedByResponse($response, $attempt);
                }
                if (!self::rewind($request, $bodyStart)) {
                    return $response;
                }

                $options['delay'] = $this->delayMs($attempt, $response);
                return $this->attempt($handler, $request, $options, $attempt + 1, $bodyStart);
            },
            function (mixed $reason) use ($handler, $request, $options, $attempt, $bodyStart) {
                if (!$reason instanceof \Throwable || !self::isRetryableTransportFailure($reason, $request)) {
                    return Create::rejectionFor($reason);
                }
                if ($attempt >= $this->maxAttempts) {
                    return Create::rejectionFor(new RetryExhaustedException(
                        sprintf('[0] Request failed after %d attempts: %s', $attempt, $reason->getMessage()),
                        0,
                        $attempt,
                    ));
                }
                if (!self::rewind($request, $bodyStart)) {
                    return Create::rejectionFor($reason);
                }

                $options['delay'] = $this->delayMs($attempt, null);
                return $this->attempt($handler, $request, $options, $attempt + 1, $bodyStart);
            },
        );
    }

    /**
     * An initiating call: only 429/503 are considered, and only retried when the opt-in
     * is on. Transport failures are never replayed (the call is a POST).
     *
     * @param callable(RequestInterface, array<int|string, mixed>): PromiseInterface $handler
     * @param array<int|string, mixed> $options
     */
    private function initiatingAttempt(
        callable $handler,
        RequestInterface $request,
        array $options,
        int $attempt,
        int $bodyStart,
    ): PromiseInterface {
        return $handler($request, $options)->then(
            function (ResponseInterface $response) use ($handler, $request, $options, $attempt, $bodyStart) {
                $status = $response->getStatusCode();
                if ($status !== 429 && $status !== 503) {
                    return $response;
                }
                if (!$this->retryInitiationBackpressure
                    || $attempt >= $this->maxAttempts
                    || !self::rewind($request, $bodyStart)
                ) {
                    throw $this->backpressure($response, $attempt);
                }

                $options['delay'] = $this->delayMs($attempt, $response);
                return $this->initiatingAttempt($handler, $request, $options, $attempt + 1, $bodyStart);
            },
        );
    }

    /**
     * Whether the request is an initiating call: createProcessInstance, deployResource,
     * publishMessage or broadcastSignal.
     */
    public static function isInitiatingCall(RequestInterface $request): bool
    {
        if (strtoupper($request->getMethod()) !== 'POST') {
            return false;
        }
        return preg_match(self::INITIATING_CALL, rtrim($request->getUri()->getPath(), '/')) === 1;
    }

    /**
     * A job command sent by the action client: the attempt budget and lease cutoff are the
     * command's {@see JobCommandRetryScope}, shared with the action client's own retries of
     * unknown outcomes. The backoff is waited here, then the cutoff is checked again right
     * before the resend.
     *
     * @param callable(RequestInterface, array<int|string, mixed>): PromiseInterface $handler
     * @param array<int|string, mixed> $options
     */
    private function scopedAttempt(
        callable $handler,
        RequestInterface $request,
        array $options,
        JobCommandRetryScope $scope,
        int $bodyStart,
    ): PromiseInterface {
        $scope->recordSend();

        return $handler($request, $options)->then(
            function (ResponseInterface $response) use ($handler, $request, $options, $scope, $bodyStart) {
                [$response, $retryable] = $this->classify($response, true);
                if (!$retryable) {
                    return $response;
                }
                if (!self::rewind($request, $bodyStart)) {
                    return $response;
                }
                if (!$scope->waitAndMaySend($this->delayMs($scope->sent(), $response))) {
                    throw $this->exhaustedByResponse($response, $scope->sent());
                }

                return $this->scopedAttempt($handler, $request, $options, $scope, $bodyStart);
            },
            function (mixed $reason) use ($handler, $request, $options, $scope, $bodyStart) {
                if (!$reason instanceof \Throwable || !self::isRetryableTransportFailure($reason, $request)) {
                    return Create::rejectionFor($reason);
                }
                if (!self::rewind($request, $bodyStart)) {
                    return Create::rejectionFor($reason);
                }
                if (!$scope->waitAndMaySend($this->delayMs($scope->sent(), null))) {
                    return Create::rejectionFor(new RetryExhaustedException(
                        sprintf('[0] Request failed after %d attempts: %s', $scope->sent(), $reason->getMessage()),
                        0,
                        $scope->sent(),
                    ));
                }

                return $this->scopedAttempt($handler, $request, $options, $scope, $bodyStart);
            },
        );
    }

    /**
     * @return array{ResponseInterface, bool} The response (body restored) and whether to retry.
     */
    private function classify(ResponseInterface $response, bool $jobCommand = false): array
    {
        $status = $response->getStatusCode();
        if ($status === 429) {
            return [$response, true];
        }
        if ($jobCommand) {
            // 503 means the command was not applied; anything else may have been.
            return [$response, $status === 503];
        }
        if ($status !== 500 && $status !== 503) {
            return [$response, false];
        }

        $size = $response->getBody()->getSize();
        if ($size !== null && $size > self::MAX_CLASSIFIED_BODY_BYTES) {
            return [$response, false];
        }
        [$response, $contents, $complete] = self::readBounded($response);
        if (!$complete) {
            // Larger than the classification limit (the size was not known up front).
            return [$response, false];
        }
        $problem = json_decode($contents, true);
        if (!is_array($problem)) {
            return [$response, false];
        }
        $title = is_string($problem['title'] ?? null) ? $problem['title'] : '';
        $detail = is_string($problem['detail'] ?? null) ? $problem['detail'] : '';

        $backpressure = $status === 503
            ? $title === self::BACKPRESSURE_MARKER
            : str_contains($title, self::BACKPRESSURE_MARKER) || str_contains($detail, self::BACKPRESSURE_MARKER);

        return [$response, $backpressure];
    }

    /**
     * Read at most {@see MAX_CLASSIFIED_BODY_BYTES} bytes of the body, so a streamed
     * response of unknown size is never buffered whole.
     *
     * The returned response always still yields the complete original body: a seekable
     * body is rewound, and a non-seekable one is replaced by the consumed bytes followed
     * by the unread remainder of the original stream.
     *
     * @return array{ResponseInterface, string, bool} The response, the bytes read (the
     *   whole body when `complete`, else the bytes read so far, at most
     *   {@see MAX_CLASSIFIED_BODY_BYTES} + 1), and whether the body ended within the limit.
     */
    private static function readBounded(ResponseInterface $response): array
    {
        $body = $response->getBody();
        $seekable = $body->isSeekable();
        if ($seekable) {
            $body->rewind();
        }

        $limit = self::MAX_CLASSIFIED_BODY_BYTES;
        $contents = '';
        while (!$body->eof() && strlen($contents) <= $limit) {
            $chunk = $body->read($limit + 1 - strlen($contents));
            if ($chunk === '') {
                break;
            }
            $contents .= $chunk;
        }
        // An empty read before EOF (a socket with no data yet) ends the loop without the
        // body being fully read: treat it as not classifiable rather than as complete, so
        // the unread remainder is preserved for the caller instead of being dropped.
        $complete = strlen($contents) <= $limit && $body->eof();

        if ($seekable) {
            $body->rewind();
        } elseif ($complete) {
            $response = $response->withBody(Utils::streamFor($contents));
        } else {
            // A PumpStream, not an AppendStream: `(string) $stream` on a non-seekable
            // AppendStream throws, and callers cast response bodies to string.
            $pending = $contents;
            $response = $response->withBody(new PumpStream(
                static function (int $length) use (&$pending, $body): string|false {
                    if ($pending !== '') {
                        $chunk = substr($pending, 0, $length);
                        $pending = (string) substr($pending, strlen($chunk));

                        return $chunk;
                    }
                    // false means end of stream; an empty read before EOF is passed on as an
                    // empty read and must not end the body early.
                    return $body->eof() ? false : $body->read($length);
                },
            ));
        }

        return [$response, $contents, $complete];
    }

    private function exhaustedByResponse(ResponseInterface $response, int $attempts): RetryExhaustedException
    {
        [$message, $contents, $problem] = $this->describeFailure($response, $attempts);
        $exception = new RetryExhaustedException($message, $response->getStatusCode(), $attempts, $response->getHeaders(), $contents);
        self::attachProblem($exception, $problem);

        return $exception;
    }

    private function backpressure(ResponseInterface $response, int $attempts): BackpressureException
    {
        [$message, $contents, $problem] = $this->describeFailure($response, $attempts, 'Backpressure: ');
        $exception = new BackpressureException($message, $response->getStatusCode(), $attempts, $response->getHeaders(), $contents);
        self::attachProblem($exception, $problem);

        return $exception;
    }

    /**
     * @return array{string, string, mixed} Message, (bounded) body and decoded body.
     */
    private function describeFailure(ResponseInterface $response, int $attempts, string $prefix = ''): array
    {
        $status = $response->getStatusCode();
        // The body may be oversized (a 429 is never classified by body); the exception
        // carries the first MAX_CLASSIFIED_BODY_BYTES bytes of it.
        [, $contents] = self::readBounded($response);
        $contents = substr($contents, 0, self::MAX_CLASSIFIED_BODY_BYTES);
        $decoded = json_decode($contents, true);
        $title = is_array($decoded) && is_string($decoded['title'] ?? null) ? $decoded['title'] : null;
        $message = sprintf(
            '[%d] %sRequest failed after %d attempt%s%s',
            $status,
            $prefix,
            $attempts,
            $attempts === 1 ? '' : 's',
            $title !== null ? " ($title)" : '',
        );

        return [$message, $contents, json_decode($contents)];
    }

    private static function attachProblem(\Camunda\Orchestration\Api\ApiException $exception, mixed $problem): void
    {
        // The generated response parsers never see an exhausted response, so populate the
        // deserialized problem here, as they do for any other error response.
        try {
            $exception->setResponseObject(ObjectSerializer::deserialize($problem, ProblemDetail::class, []));
        } catch (\Throwable) {
            // Non-problem error bodies stay available through getResponseBody().
        }
    }

    private function delayMs(int $failedAttempt, ?ResponseInterface $response): int
    {
        $ceiling = min($this->baseDelayMs * (2 ** ($failedAttempt - 1)), $this->maxDelayMs);
        $delay = (int) floor(($this->random)() * $ceiling);

        $retryAfter = $response !== null ? self::retryAfterMs($response) : null;

        return $retryAfter !== null ? max($delay, $retryAfter) : $delay;
    }

    private static function retryAfterMs(ResponseInterface $response): ?int
    {
        $value = trim($response->getHeaderLine('Retry-After'));
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return min((int) $value * 1000, self::MAX_RETRY_AFTER_MS);
        }
        $date = self::parseHttpDate($value);
        if ($date === null) {
            return null;
        }
        $ms = ($date->getTimestamp() - time()) * 1000;

        return $ms > 0 ? min($ms, self::MAX_RETRY_AFTER_MS) : null;
    }

    /**
     * Parse an HTTP-date. RFC 9110 requires recipients to accept the preferred
     * IMF-fixdate and the obsolete RFC 850 and asctime formats (the latter has no zone
     * and is always GMT). A value naming an impossible date or time is rejected.
     */
    private static function parseHttpDate(string $value): ?\DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        foreach (['D, d M Y H:i:s \\G\\M\\T', 'l, d-M-y H:i:s \\G\\M\\T', 'D M j H:i:s Y'] as $format) {
            $candidate = (string) preg_replace('/ {2,}/', ' ', $value);
            $date = \DateTimeImmutable::createFromFormat($format, $candidate, $utc);
            // createFromFormat() normalises impossible dates (31 Feb becomes 3 Mar) rather
            // than failing; accept only a value that formats back to what was parsed.
            if ($date !== false && strcasecmp($date->format($format), $candidate) === 0) {
                return $date;
            }
        }

        return null;
    }

    private static function isJobActivation(RequestInterface $request): bool
    {
        return strtoupper($request->getMethod()) === 'POST'
            && str_ends_with(rtrim($request->getUri()->getPath(), '/'), '/jobs/activation');
    }

    /**
     * Whether the request is a job command (complete, fail, throw error), which must not be
     * replayed unless the server confirms it was not applied.
     */
    public static function isJobCommand(RequestInterface $request): bool
    {
        return strtoupper($request->getMethod()) === 'POST'
            && preg_match('#/jobs/[^/]+/(completion|failure|error)$#', rtrim($request->getUri()->getPath(), '/')) === 1;
    }

    /**
     * Whether a transport failure certainly happened before the request was sent, judged
     * by the curl error number. A failure without one (e.g. a timeout) is not assumed to be.
     */
    private static function failedBeforeSending(\Throwable $failure): bool
    {
        // Guzzle reports some pre-send failures (e.g. proxy DNS, errno 5) as a plain
        // response-less RequestException rather than a ConnectException.
        $responseless = $failure instanceof ConnectException
            || ($failure instanceof RequestException && !$failure->hasResponse());
        if (!$responseless) {
            return false;
        }
        $errno = $failure->getHandlerContext()['errno'] ?? null;

        return \is_int($errno) && \in_array($errno, self::PRE_SEND_CURL_ERRORS, true);
    }

    private static function isRetryableTransportFailure(\Throwable $failure, RequestInterface $request): bool
    {
        if (self::isJobCommand($request)) {
            return self::failedBeforeSending($failure);
        }
        if (!in_array(strtoupper($request->getMethod()), self::IDEMPOTENT_METHODS, true)) {
            return false;
        }
        if ($failure instanceof ConnectException) {
            return true;
        }

        return $failure instanceof RequestException
            && !$failure->hasResponse()
            && !$failure instanceof TooManyRedirectsException;
    }

    /** Where the request body stream is positioned before the first attempt (0 if not seekable). */
    private static function bodyStart(RequestInterface $request): int
    {
        $body = $request->getBody();

        return $body->isSeekable() ? $body->tell() : 0;
    }

    /**
     * Seek the request body back to where the first attempt started reading, so every
     * attempt sends the same bytes; false when that is impossible.
     */
    private static function rewind(RequestInterface $request, int $bodyStart): bool
    {
        $body = $request->getBody();
        if (!$body->isSeekable()) {
            return false;
        }
        $body->seek($bodyStart);

        return true;
    }
}
