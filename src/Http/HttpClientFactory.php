<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Http;

use Camunda\Orchestration\Auth\AuthProvider;
use Camunda\Orchestration\Config\CamundaConfiguration;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\HandlerStack;

/**
 * Builds the Guzzle client the SDK uses when the caller does not supply one:
 * authentication, retry/backoff and mTLS wiring derived from the configuration.
 */
final class HttpClientFactory
{
    /**
     * @param (callable(\Psr\Http\Message\RequestInterface, array<int|string, mixed>): \GuzzleHttp\Promise\PromiseInterface)|null $handler
     *   Transport handler; defaults to Guzzle's automatic choice. Mainly useful for tests.
     */
    public static function create(
        CamundaConfiguration $config,
        AuthProvider $auth,
        ?callable $handler = null,
    ): ClientInterface {
        $stack = HandlerStack::create($handler);
        // Retry wraps auth (it is pushed first, so it sits outside), which makes every
        // attempt ask the auth provider again: a token can expire during a backoff wait.
        // The auth middleware also passes the scheduled `delay` on to the provider, because
        // the transport waits only after auth has run.
        $stack->push(new RetryMiddleware(
            $config->httpRetryMaxAttempts,
            $config->httpRetryBaseDelayMs,
            $config->httpRetryMaxDelayMs,
            retryInitiationBackpressure: $config->retryInitiationBackpressure,
        ), 'camunda_retry');
        $stack->push(new AuthMiddleware($auth), 'camunda_auth');

        /** @var array<string, mixed> $options */
        $options = [
            'handler' => $stack,
            'http_errors' => false,
        ];

        $options += self::tlsOptions($config);

        return new GuzzleClient($options);
    }

    /**
     * Builds the PSR-18 client for the OAuth token exchange, with the same mTLS and
     * custom-CA options as the REST client, so a token endpoint behind a private CA or
     * one that requires a client certificate works too.
     *
     * @param (callable(\Psr\Http\Message\RequestInterface, array<int|string, mixed>): \GuzzleHttp\Promise\PromiseInterface)|null $handler
     *   Transport handler; defaults to Guzzle's automatic choice. Mainly useful for tests.
     */
    public static function createTokenClient(
        CamundaConfiguration $config,
        ?callable $handler = null,
    ): GuzzleClient {
        /** @var array<string, mixed> $options */
        $options = [
            'handler' => HandlerStack::create($handler),
            'http_errors' => false,
        ];

        return new GuzzleClient($options + self::tlsOptions($config));
    }

    /**
     * The Guzzle request options for mTLS and a custom CA bundle.
     *
     * @return array<string, mixed>
     */
    private static function tlsOptions(CamundaConfiguration $config): array
    {
        // Advisory only: warns about P-256 / RSA < 3072 material, never rejects it and
        // never restricts what TLS negotiates.
        TlsKeyStrengthCheck::warnIfWeak($config);

        $options = [];
        if ($config->mtlsCertPath !== null) {
            $options['cert'] = $config->mtlsKeyPassphrase !== null
                ? [$config->mtlsCertPath, $config->mtlsKeyPassphrase]
                : $config->mtlsCertPath;
        }
        if ($config->mtlsKeyPath !== null) {
            $options['ssl_key'] = $config->mtlsKeyPassphrase !== null
                ? [$config->mtlsKeyPath, $config->mtlsKeyPassphrase]
                : $config->mtlsKeyPath;
        }
        if ($config->mtlsCaPath !== null) {
            $options['verify'] = $config->mtlsCaPath;
        }

        return $options;
    }
}
