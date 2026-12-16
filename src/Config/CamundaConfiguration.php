<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Config;

use Camunda\Orchestration\Exception\ConfigurationException;

/**
 * Immutable, fully-resolved Camunda SDK configuration.
 *
 * Produced by {@see ConfigResolver}. All defaults, environment merging, aliasing and
 * auth-strategy auto-detection happen in the resolver; by the time you hold one of
 * these, every value is final.
 */
final class CamundaConfiguration implements \JsonSerializable
{
    /** Shown wherever a credential would otherwise be dumped (issue #111). */
    private const REDACTED = '***';

    /**
     * The server's built-in tenant identifier, used when no tenant is configured.
     * Matches the Camunda Java client's `CommandWithTenantStep.DEFAULT_TENANT_IDENTIFIER`.
     */
    public const DEFAULT_TENANT_ID = '<default>';

    /**
     * @param 'NONE'|'OAUTH'|'BASIC'|'BEARER' $authStrategy
     * @param list<string> $tenantIds
     */
    public function __construct(
        public readonly string $restAddress,
        public readonly string $authStrategy,
        public readonly string $oauthUrl = 'https://login.cloud.camunda.io/oauth/token',
        public readonly string $tokenAudience = 'zeebe.camunda.io',
        public readonly ?string $clientId = null,
        public readonly ?string $clientSecret = null,
        public readonly ?string $basicAuthUsername = null,
        public readonly ?string $basicAuthPassword = null,
        public readonly array $tenantIds = [],
        public readonly ?string $mtlsCertPath = null,
        public readonly ?string $mtlsKeyPath = null,
        public readonly ?string $mtlsCaPath = null,
        public readonly ?string $mtlsKeyPassphrase = null,
        public readonly string $logLevel = 'warn',
        public readonly int $workerMaxJobs = 32,
        public readonly int $workerTimeoutMs = 60000,
        public readonly int $workerRequestTimeoutMs = 10000,
        public readonly ?string $workerName = null,
        public readonly int $httpRetryMaxAttempts = 3,
        public readonly int $httpRetryBaseDelayMs = 100,
        public readonly int $httpRetryMaxDelayMs = 2000,
        public readonly UnfencedFailAndError $jobCommandRetryUnfencedFailAndError = UnfencedFailAndError::Off,
        public readonly int $jobCommandRetryLeaseMarginMs = 2000,
        public readonly ?string $bearerToken = null,
        public readonly bool $retryInitiationBackpressure = false,
    ) {
        if ($authStrategy === 'BEARER' && ($bearerToken === null || trim($bearerToken) === '')) {
            throw new ConfigurationException(
                'CAMUNDA_BEARER_TOKEN is required when CAMUNDA_AUTH_STRATEGY=BEARER.'
            );
        }
    }

    /**
     * The configuration as `var_dump()` and `print_r()` show it, with every credential
     * replaced by a fixed marker. Symfony's VarDumper (and so Symfony's and Laravel's
     * `dump()`/`dd()`) ignores this hook and still shows the real properties.
     *
     * A credential that is not set stays `null`, so "missing" and "redacted" remain
     * distinguishable when you are debugging a configuration problem.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'restAddress' => $this->restAddress,
            'authStrategy' => $this->authStrategy,
            'oauthUrl' => $this->oauthUrl,
            'tokenAudience' => $this->tokenAudience,
            'clientId' => $this->clientId,
            'clientSecret' => self::redact($this->clientSecret),
            'basicAuthUsername' => $this->basicAuthUsername,
            'basicAuthPassword' => self::redact($this->basicAuthPassword),
            'tenantIds' => $this->tenantIds,
            'mtlsCertPath' => $this->mtlsCertPath,
            'mtlsKeyPath' => $this->mtlsKeyPath,
            'mtlsCaPath' => $this->mtlsCaPath,
            'mtlsKeyPassphrase' => self::redact($this->mtlsKeyPassphrase),
            'logLevel' => $this->logLevel,
            'workerMaxJobs' => $this->workerMaxJobs,
            'workerTimeoutMs' => $this->workerTimeoutMs,
            'workerRequestTimeoutMs' => $this->workerRequestTimeoutMs,
            'workerName' => $this->workerName,
            'httpRetryMaxAttempts' => $this->httpRetryMaxAttempts,
            'httpRetryBaseDelayMs' => $this->httpRetryBaseDelayMs,
            'httpRetryMaxDelayMs' => $this->httpRetryMaxDelayMs,
            'jobCommandRetryUnfencedFailAndError' => $this->jobCommandRetryUnfencedFailAndError->value,
            'jobCommandRetryLeaseMarginMs' => $this->jobCommandRetryLeaseMarginMs,
            'bearerToken' => self::redact($this->bearerToken),
            'retryInitiationBackpressure' => $this->retryInitiationBackpressure,
        ];
    }

    /**
     * The same redacted view for `json_encode()`, which structured loggers and crash
     * reporters reach for.
     *
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->__debugInfo();
    }

    /** Keep "not set" and "set but hidden" distinguishable. */
    private static function redact(?string $value): ?string
    {
        return $value === null ? null : self::REDACTED;
    }

    /**
     * The effective default tenant: the first configured tenant id
     * (`CAMUNDA_TENANT_ID` / `CAMUNDA_TENANT_IDS`), or `<default>` when none is configured.
     * Sent on tenant-scoped commands when the caller passes no tenant.
     */
    public function defaultTenantId(): string
    {
        return $this->tenantIds[0] ?? self::DEFAULT_TENANT_ID;
    }

    /**
     * The tenant ids job activation uses when the caller passes none: the configured
     * tenant ids, or `['<default>']` when none are configured.
     *
     * @return non-empty-list<string>
     */
    public function defaultJobTenantIds(): array
    {
        return $this->tenantIds !== [] ? $this->tenantIds : [self::DEFAULT_TENANT_ID];
    }
}
