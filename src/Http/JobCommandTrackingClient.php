<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

use Camunda\Orchestration\Worker\JobActionClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Promise\PromiseInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Decorates the HTTP client handed to generated API groups so every job command
 * (complete, fail, throw error) is recorded before it is sent, whatever sent it: a
 * {@see JobActionClient}, or a direct API call such as `client()->completeJob(...)`
 * (issue #198). Once a command for a job was sent, the job worker sends no second
 * completion and no follow-up `failJob` for it.
 *
 * @internal
 */
final class JobCommandTrackingClient implements ClientInterface
{
    public function __construct(private readonly ClientInterface $inner)
    {
    }

    /** @param array<string, mixed> $options */
    public function send(RequestInterface $request, array $options = []): ResponseInterface
    {
        self::record($request);
        return $this->inner->send($request, $options);
    }

    /** @param array<string, mixed> $options */
    public function sendAsync(RequestInterface $request, array $options = []): PromiseInterface
    {
        self::record($request);
        return $this->inner->sendAsync($request, $options);
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, $uri, array $options = []): ResponseInterface
    {
        return $this->inner->request($method, $uri, $options);
    }

    /** @param array<string, mixed> $options */
    public function requestAsync(string $method, $uri, array $options = []): PromiseInterface
    {
        return $this->inner->requestAsync($method, $uri, $options);
    }

    /** @deprecated Mirrors {@see ClientInterface::getConfig()}. */
    public function getConfig(?string $option = null)
    {
        return $this->inner->getConfig($option);
    }

    private static function record(RequestInterface $request): void
    {
        if (strtoupper($request->getMethod()) === 'POST'
            && preg_match('#/jobs/([^/]+)/(?:completion|failure|error)$#', rtrim($request->getUri()->getPath(), '/'), $m) === 1) {
            JobActionClient::recordCommandSent(rawurldecode($m[1]));
        }
    }
}
