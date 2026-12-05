<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Auth;

use Camunda\Orchestration\Exception\ConfigurationException;

/**
 * Static bearer token authentication (`CAMUNDA_AUTH_STRATEGY=BEARER`).
 *
 * Sends `Authorization: Bearer <token>` on every request. The token is never
 * refreshed. Used, for example, to reach a remote Nano server (>= 0.16.0) that
 * was started with `NANOBPM_API_TOKEN`.
 */
final class BearerAuthProvider implements AuthProvider
{
    private readonly string $header;

    public function __construct(string $token)
    {
        $token = trim($token);
        if ($token === '') {
            throw new ConfigurationException(
                'CAMUNDA_BEARER_TOKEN is required when CAMUNDA_AUTH_STRATEGY=BEARER.'
            );
        }
        $this->header = 'Bearer ' . $token;
    }

    public function getHeaders(): array
    {
        return ['Authorization' => $this->header];
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['header' => 'Bearer ***'];
    }
}
