<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

use Camunda\Orchestration\Auth\AuthProvider;
use Camunda\Orchestration\Auth\DelayAwareAuthProvider;
use Camunda\Orchestration\Exception\RetryExhaustedException;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;

/**
 * Guzzle middleware that stamps the current {@see AuthProvider} headers onto every
 * outgoing request. Kept as middleware (rather than static config) so that OAuth token
 * refresh happens transparently on each call.
 *
 * Guzzle's `delay` request option (milliseconds, set by the retry middleware for its
 * backoff) is applied by the transport after this middleware has run. A
 * {@see DelayAwareAuthProvider} is told about it, so the credentials it returns are
 * still valid when the delayed request is actually sent.
 *
 * Getting the headers can block (an OAuth token refresh), so for a job command resent
 * after an unknown outcome the command's lease cutoff ({@see JobCommandRetryScope}) is
 * checked again once the headers are in hand, immediately before the request goes to
 * the transport: a refresh that ran past the cutoff drops the retry (issue #200).
 */
final class AuthMiddleware
{
    public function __construct(private readonly AuthProvider $authProvider)
    {
    }

    /**
     * @param callable(RequestInterface, array<string, mixed>): mixed $handler
     * @return callable(RequestInterface, array<string, mixed>): mixed
     */
    public function __invoke(callable $handler): callable
    {
        return function (RequestInterface $request, array $options) use ($handler) {
            $headers = $this->authProvider instanceof DelayAwareAuthProvider
                ? $this->authProvider->getHeadersValidFor(self::delaySeconds($options))
                : $this->authProvider->getHeaders();
            foreach ($headers as $name => $value) {
                $request = $request->withHeader($name, $value);
            }
            $scope = RetryMiddleware::isJobCommand($request) ? JobCommandRetryScope::active() : null;
            if ($scope !== null && !$scope->maySendNow()) {
                // Never leaves the process: undo the retry middleware's count, if it made one.
                $scope->cancelSend();

                return Create::rejectionFor(new RetryExhaustedException(
                    sprintf('[0] Job command not resent: the lease cutoff passed before the request could be sent (after %d attempts)', $scope->sent()),
                    0,
                    $scope->sent(),
                ));
            }
            $scope?->dispatched();
            /** @var array<string, mixed> $options */
            return $handler($request, $options);
        };
    }

    /**
     * @param array<int|string, mixed> $options
     */
    private static function delaySeconds(array $options): float
    {
        $delay = $options['delay'] ?? null;

        return is_numeric($delay) && (float) $delay > 0 ? (float) $delay / 1000 : 0.0;
    }
}
