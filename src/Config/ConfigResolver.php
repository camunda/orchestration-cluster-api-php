<?php

declare(strict_types=1);

namespace Camunda\Orchestration\Config;

use Camunda\Orchestration\Exception\ConfigurationException;

/**
 * Resolves {@see CamundaConfiguration} from an environment map (optionally overlaid
 * with an explicit override map and a `.env` file), mirroring the resolution rules
 * shared across the Camunda Orchestration Cluster SDKs.
 *
 * Resolution order (highest precedence first):
 *   1. explicit overrides passed to {@see resolve()}
 *   2. process environment (and `.env` when CAMUNDA_LOAD_ENVFILE is set)
 *   3. built-in defaults
 *
 * Auth strategy is taken from CAMUNDA_AUTH_STRATEGY when set, otherwise auto-detected:
 * OAuth credentials => OAUTH, basic credentials => BASIC, BEARER only when
 * CAMUNDA_BEARER_TOKEN is the sole credential set (no OAuth/Basic field, even a
 * partial one), none => NONE. If both OAuth and basic credentials are present the strategy
 * must be set explicitly.
 */
final class ConfigResolver
{
    private const DEFAULT_REST_ADDRESS = 'http://localhost:8080/v2';
    private const DEFAULT_OAUTH_URL = 'https://login.cloud.camunda.io/oauth/token';
    private const DEFAULT_AUDIENCE = 'zeebe.camunda.io';

    /** Environment keys the SDK understands. */
    public const CONFIG_KEYS = [
        'ZEEBE_REST_ADDRESS',
        'CAMUNDA_REST_ADDRESS',
        'CAMUNDA_TOKEN_AUDIENCE',
        'CAMUNDA_OAUTH_URL',
        'CAMUNDA_AUTH_STRATEGY',
        'CAMUNDA_BASIC_AUTH_USERNAME',
        'CAMUNDA_BASIC_AUTH_PASSWORD',
        'CAMUNDA_BEARER_TOKEN',
        'CAMUNDA_CLIENT_ID',
        'CAMUNDA_CLIENT_SECRET',
        'CAMUNDA_CLIENT_AUTH_CLIENTID',
        'CAMUNDA_CLIENT_AUTH_CLIENTSECRET',
        'CAMUNDA_SDK_LOG_LEVEL',
        'CAMUNDA_TENANT_ID',
        'CAMUNDA_TENANT_IDS',
        'CAMUNDA_WORKER_TIMEOUT',
        'CAMUNDA_WORKER_MAX_CONCURRENT_JOBS',
        'CAMUNDA_WORKER_REQUEST_TIMEOUT',
        'CAMUNDA_WORKER_NAME',
        'CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS',
        'CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS',
        'CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS',
        'CAMUNDA_JOB_COMMAND_RETRY_UNFENCED',
        'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS',
        'CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE',
        'CAMUNDA_MTLS_CERT_PATH',
        'CAMUNDA_MTLS_KEY_PATH',
        'CAMUNDA_MTLS_CA_PATH',
        'CAMUNDA_MTLS_KEY_PASSPHRASE',
        'CAMUNDA_LOAD_ENVFILE',
    ];

    /**
     * Structured metadata for every supported environment variable, used to
     * generate the configuration reference table in the README. The default
     * values here are the effective SDK defaults applied by {@see resolve()}.
     *
     * @return list<array{variable: string, default: string, description: string}>
     */
    public static function configReference(): array
    {
        return [
            ['variable' => 'CAMUNDA_REST_ADDRESS', 'default' => self::DEFAULT_REST_ADDRESS, 'description' => 'Cluster REST endpoint. `/v2` is appended automatically when absent.'],
            ['variable' => 'ZEEBE_REST_ADDRESS', 'default' => '', 'description' => 'Legacy alias for `CAMUNDA_REST_ADDRESS` (used only when the latter is unset).'],
            ['variable' => 'CAMUNDA_AUTH_STRATEGY', 'default' => '', 'description' => '`NONE`, `BASIC`, `OAUTH`, or `BEARER`. Auto-detected from the supplied credentials when unset (`BEARER` only when `CAMUNDA_BEARER_TOKEN` is the sole credential set).'],
            ['variable' => 'CAMUNDA_CLIENT_ID', 'default' => '', 'description' => 'OAuth client id.'],
            ['variable' => 'CAMUNDA_CLIENT_SECRET', 'default' => '', 'description' => 'OAuth client secret.'],
            ['variable' => 'CAMUNDA_CLIENT_AUTH_CLIENTID', 'default' => '', 'description' => 'Legacy alias for `CAMUNDA_CLIENT_ID`.'],
            ['variable' => 'CAMUNDA_CLIENT_AUTH_CLIENTSECRET', 'default' => '', 'description' => 'Legacy alias for `CAMUNDA_CLIENT_SECRET`.'],
            ['variable' => 'CAMUNDA_OAUTH_URL', 'default' => self::DEFAULT_OAUTH_URL, 'description' => 'OAuth token endpoint.'],
            ['variable' => 'CAMUNDA_TOKEN_AUDIENCE', 'default' => self::DEFAULT_AUDIENCE, 'description' => 'OAuth token audience.'],
            ['variable' => 'CAMUNDA_BASIC_AUTH_USERNAME', 'default' => '', 'description' => 'Basic-auth username.'],
            ['variable' => 'CAMUNDA_BASIC_AUTH_PASSWORD', 'default' => '', 'description' => 'Basic-auth password.'],
            ['variable' => 'CAMUNDA_BEARER_TOKEN', 'default' => '', 'description' => 'Static bearer token sent as `Authorization: Bearer <token>` on every request when `CAMUNDA_AUTH_STRATEGY=BEARER` (e.g. a remote Nano server\'s `NANOBPM_API_TOKEN`). Never refreshed. Redacted in configuration dumps.'],
            ['variable' => 'CAMUNDA_TENANT_ID', 'default' => '', 'description' => 'Default tenant id applied to tenant-scoped commands when the caller passes none (`<default>` when unset).'],
            ['variable' => 'CAMUNDA_TENANT_IDS', 'default' => '', 'description' => 'Comma-separated default tenant ids (e.g. for job activation).'],
            ['variable' => 'CAMUNDA_SDK_LOG_LEVEL', 'default' => 'warn', 'description' => 'SDK log level (`error`, `warn`, `info`, `debug`).'],
            ['variable' => 'CAMUNDA_WORKER_MAX_CONCURRENT_JOBS', 'default' => '32', 'description' => 'Default maximum number of jobs a worker activates at once.'],
            ['variable' => 'CAMUNDA_WORKER_TIMEOUT', 'default' => '60000', 'description' => 'Default job activation timeout, in milliseconds.'],
            ['variable' => 'CAMUNDA_WORKER_REQUEST_TIMEOUT', 'default' => '10000', 'description' => 'Default long-poll request timeout, in milliseconds.'],
            ['variable' => 'CAMUNDA_WORKER_NAME', 'default' => '', 'description' => 'Default worker name reported when activating jobs.'],
            ['variable' => 'CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS', 'default' => '3', 'description' => 'Maximum total HTTP attempts (including the first) for transient failures: 429, broker backpressure (`RESOURCE_EXHAUSTED` on 500/503) and, for idempotent methods, connection failures. `1` disables retry. Applies to the SDK-built HTTP client only; the job-activation long poll is never retried.'],
            ['variable' => 'CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS', 'default' => '100', 'description' => 'Base delay in milliseconds for exponential backoff with full jitter between HTTP retries. A `Retry-After` header raises the wait to at least the server value (capped at 60 seconds).'],
            ['variable' => 'CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS', 'default' => '2000', 'description' => 'Maximum delay cap in milliseconds for HTTP retry backoff.'],
            ['variable' => 'CAMUNDA_JOB_COMMAND_RETRY_UNFENCED', 'default' => 'off', 'description' => 'Whether `failJob`/`throwError` without a job lease token are retried after an unknown outcome (504, timeout, reset after send). `off`: never. `within-lease`: only until the job deadline minus `CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS`. Leased commands and `completeJob` are always retried. A job worker option overrides it.'],
            ['variable' => 'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS', 'default' => '2000', 'description' => 'Safety margin in milliseconds before the job deadline at which `within-lease` retries stop.'],
            ['variable' => 'CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE', 'default' => 'off', 'description' => 'Whether initiating calls (`createProcessInstance`, `deployResource`, `publishMessage`, `broadcastSignal`) are retried on HTTP 429 / 503. `off`: they are sent once and raise `BackpressureException`, so the SDK never queues work on the producer path. `on`: they are retried with the `CAMUNDA_SDK_HTTP_RETRY_*` backoff and budget, and raise `BackpressureException` when it is spent.'],
            ['variable' => 'CAMUNDA_MTLS_CERT_PATH', 'default' => '', 'description' => 'Path to the client certificate for mutual TLS. Use ECDSA P-384 or RSA-3072+ keys (CNSA 1.0); P-256 or RSA under 3072 bits logs a warning but still connects.'],
            ['variable' => 'CAMUNDA_MTLS_KEY_PATH', 'default' => '', 'description' => 'Path to the client private key for mutual TLS. Use ECDSA P-384 or RSA-3072+ (CNSA 1.0).'],
            ['variable' => 'CAMUNDA_MTLS_CA_PATH', 'default' => '', 'description' => 'Path to the CA bundle used to verify the server certificate. For a private CA use ECDSA P-384 or RSA-3072+ (Chrome distrusts P-256 CA keys from 2027-03-15); the SDK still accepts any chain.'],
            ['variable' => 'CAMUNDA_MTLS_KEY_PASSPHRASE', 'default' => '', 'description' => 'Passphrase protecting the mTLS client key, if any.'],
            ['variable' => 'CAMUNDA_LOAD_ENVFILE', 'default' => '', 'description' => 'Load configuration from a `.env` file. Set to `true` or a file path.'],
        ];
    }

    /**
     * @param array<string, string> $overrides Explicit configuration (highest precedence).
     * @param array<string, string>|null $environment Environment map; defaults to getenv().
     */
    public static function resolve(array $overrides = [], ?array $environment = null): CamundaConfiguration
    {
        $env = $environment ?? self::readEnv();
        $merged = self::merge($env, $overrides);

        $restAddress = self::normalizeRestAddress(
            self::first($merged, 'CAMUNDA_REST_ADDRESS', 'ZEEBE_REST_ADDRESS') ?? self::DEFAULT_REST_ADDRESS
        );

        $clientId = self::first($merged, 'CAMUNDA_CLIENT_ID', 'CAMUNDA_CLIENT_AUTH_CLIENTID');
        $clientSecret = self::first($merged, 'CAMUNDA_CLIENT_SECRET', 'CAMUNDA_CLIENT_AUTH_CLIENTSECRET');
        $basicUser = self::value($merged, 'CAMUNDA_BASIC_AUTH_USERNAME');
        $basicPass = self::value($merged, 'CAMUNDA_BASIC_AUTH_PASSWORD');

        $bearerToken = self::value($merged, 'CAMUNDA_BEARER_TOKEN');

        $strategy = self::resolveStrategy($merged, $clientId, $clientSecret, $basicUser, $basicPass, $bearerToken);
        self::validateStrategy($strategy, $clientId, $clientSecret, $basicUser, $basicPass, $bearerToken);

        return new CamundaConfiguration(
            restAddress: $restAddress,
            authStrategy: $strategy,
            oauthUrl: self::value($merged, 'CAMUNDA_OAUTH_URL') ?? self::DEFAULT_OAUTH_URL,
            tokenAudience: self::value($merged, 'CAMUNDA_TOKEN_AUDIENCE') ?? self::DEFAULT_AUDIENCE,
            clientId: $clientId,
            clientSecret: $clientSecret,
            basicAuthUsername: $basicUser,
            basicAuthPassword: $basicPass,
            tenantIds: self::resolveTenantIds($merged),
            mtlsCertPath: self::value($merged, 'CAMUNDA_MTLS_CERT_PATH'),
            mtlsKeyPath: self::value($merged, 'CAMUNDA_MTLS_KEY_PATH'),
            mtlsCaPath: self::value($merged, 'CAMUNDA_MTLS_CA_PATH'),
            mtlsKeyPassphrase: self::value($merged, 'CAMUNDA_MTLS_KEY_PASSPHRASE'),
            logLevel: self::value($merged, 'CAMUNDA_SDK_LOG_LEVEL') ?? 'warn',
            workerMaxJobs: self::intValue($merged, 'CAMUNDA_WORKER_MAX_CONCURRENT_JOBS', 32),
            workerTimeoutMs: self::intValue($merged, 'CAMUNDA_WORKER_TIMEOUT', 60000),
            workerRequestTimeoutMs: self::intValue($merged, 'CAMUNDA_WORKER_REQUEST_TIMEOUT', 10000),
            workerName: self::value($merged, 'CAMUNDA_WORKER_NAME'),
            httpRetryMaxAttempts: max(1, self::intValue($merged, 'CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS', 3)),
            httpRetryBaseDelayMs: self::intValue($merged, 'CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS', 100),
            httpRetryMaxDelayMs: self::intValue($merged, 'CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS', 2000),
            jobCommandRetryUnfencedFailAndError: self::resolveUnfenced($merged),
            jobCommandRetryLeaseMarginMs: self::resolveLeaseMargin($merged),
            bearerToken: $bearerToken,
            retryInitiationBackpressure: self::resolveInitiationRetryBackpressure($merged),
        );
    }

    /** @return array<string, string> */
    private static function readEnv(): array
    {
        $out = [];
        foreach (self::CONFIG_KEYS as $key) {
            $val = getenv($key);
            if ($val !== false) {
                $out[$key] = $val;
            }
        }

        $loadEnvfile = trim($out['CAMUNDA_LOAD_ENVFILE'] ?? '');
        if ($loadEnvfile !== '') {
            foreach (self::dotenvValues($loadEnvfile) as $key => $value) {
                // Real environment wins over .env values.
                $out[$key] ??= $value;
            }
        }

        return $out;
    }

    /**
     * @return array<string, string>
     */
    private static function dotenvValues(string $loadEnvfile): array
    {
        if (!class_exists(\Dotenv\Dotenv::class)) {
            return [];
        }
        $lower = strtolower($loadEnvfile);
        $path = in_array($lower, ['true', '1', 'yes'], true)
            ? getcwd() . '/.env'
            : $loadEnvfile;
        if (!is_file($path)) {
            return [];
        }

        try {
            /** @var array<string, string> $parsed */
            $parsed = \Dotenv\Dotenv::parse((string) file_get_contents($path));
            return $parsed;
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param array<string, string> $env
     * @param array<string, string> $overrides
     * @return array<string, string>
     */
    private static function merge(array $env, array $overrides): array
    {
        foreach ($overrides as $key => $value) {
            $env[$key] = $value;
        }
        return $env;
    }

    private static function normalizeRestAddress(string $address): string
    {
        $address = rtrim($address, '/');
        if (!preg_match('#/v\d+$#', $address)) {
            $address .= '/v2';
        }
        return $address;
    }

    /**
     * @param array<string, string> $merged
     * @return 'NONE'|'OAUTH'|'BASIC'|'BEARER'
     */
    private static function resolveStrategy(
        array $merged,
        ?string $clientId,
        ?string $clientSecret,
        ?string $basicUser,
        ?string $basicPass,
        ?string $bearerToken,
    ): string {
        $explicit = strtoupper(trim($merged['CAMUNDA_AUTH_STRATEGY'] ?? ''));
        if ($explicit !== '') {
            if (!in_array($explicit, ['NONE', 'OAUTH', 'BASIC', 'BEARER'], true)) {
                throw new ConfigurationException(
                    "CAMUNDA_AUTH_STRATEGY must be one of NONE, OAUTH, BASIC, BEARER (got \"$explicit\")."
                );
            }
            /** @var 'NONE'|'OAUTH'|'BASIC'|'BEARER' $explicit */
            return $explicit;
        }

        $hasOauth = $clientId !== null && $clientSecret !== null;
        $hasBasic = $basicUser !== null && $basicPass !== null;

        if ($hasOauth && $hasBasic) {
            throw new ConfigurationException(
                'Both OAuth (CAMUNDA_CLIENT_ID/SECRET) and Basic auth '
                . '(CAMUNDA_BASIC_AUTH_USERNAME/PASSWORD) credentials are set, but '
                . 'CAMUNDA_AUTH_STRATEGY is not configured. Set it to OAUTH or BASIC.'
            );
        }
        if ($hasOauth) {
            return 'OAUTH';
        }
        if ($hasBasic) {
            return 'BASIC';
        }
        if ($bearerToken !== null
            && $clientId === null && $clientSecret === null
            && $basicUser === null && $basicPass === null
        ) {
            return 'BEARER';
        }
        return 'NONE';
    }

    private static function validateStrategy(
        string $strategy,
        ?string $clientId,
        ?string $clientSecret,
        ?string $basicUser,
        ?string $basicPass,
        ?string $bearerToken,
    ): void {
        if ($strategy === 'OAUTH' && ($clientId === null || $clientSecret === null)) {
            throw new ConfigurationException(
                'CAMUNDA_CLIENT_ID and CAMUNDA_CLIENT_SECRET are required when CAMUNDA_AUTH_STRATEGY=OAUTH.'
            );
        }
        if ($strategy === 'BASIC' && ($basicUser === null || $basicPass === null)) {
            throw new ConfigurationException(
                'CAMUNDA_BASIC_AUTH_USERNAME and CAMUNDA_BASIC_AUTH_PASSWORD are required when '
                . 'CAMUNDA_AUTH_STRATEGY=BASIC.'
            );
        }
        if ($strategy === 'BEARER' && $bearerToken === null) {
            throw new ConfigurationException(
                'CAMUNDA_BEARER_TOKEN is required when CAMUNDA_AUTH_STRATEGY=BEARER.'
            );
        }
    }

    /**
     * @param array<string, string> $merged
     */
    private static function resolveUnfenced(array $merged): UnfencedFailAndError
    {
        $raw = self::value($merged, 'CAMUNDA_JOB_COMMAND_RETRY_UNFENCED');
        if ($raw === null) {
            return UnfencedFailAndError::Off;
        }
        $mode = UnfencedFailAndError::tryFrom(strtolower($raw));
        if ($mode === null) {
            throw new ConfigurationException(
                "CAMUNDA_JOB_COMMAND_RETRY_UNFENCED must be one of off, within-lease (got \"$raw\")."
            );
        }

        return $mode;
    }

    /**
     * @param array<string, string> $merged
     */
    private static function resolveLeaseMargin(array $merged): int
    {
        $raw = self::value($merged, 'CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS');
        if ($raw === null) {
            return 2000;
        }
        if (preg_match('/^\d+$/', $raw) !== 1 || strlen($raw) > 12) {
            throw new ConfigurationException(
                "CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS must be a non-negative integer (got \"$raw\")."
            );
        }

        return (int) $raw;
    }

    /**
     * `on` / `off` (also `true` / `false`); off by default.
     *
     * @param array<string, string> $merged
     */
    private static function resolveInitiationRetryBackpressure(array $merged): bool
    {
        $raw = self::value($merged, 'CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE');
        if ($raw === null) {
            return false;
        }

        return match (strtolower(trim($raw))) {
            'on', 'true' => true,
            'off', 'false' => false,
            default => throw new ConfigurationException(
                "CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE must be one of on, off (got \"$raw\")."
            ),
        };
    }

    /**
     * @param array<string, string> $merged
     * @return list<string>
     */
    private static function resolveTenantIds(array $merged): array
    {
        $ids = self::value($merged, 'CAMUNDA_TENANT_IDS');
        if ($ids !== null) {
            return array_values(array_filter(array_map('trim', explode(',', $ids)), static fn ($v) => $v !== ''));
        }
        $single = self::value($merged, 'CAMUNDA_TENANT_ID');
        return $single !== null ? [$single] : [];
    }

    /**
     * @param array<string, string> $merged
     */
    private static function first(array $merged, string ...$keys): ?string
    {
        foreach ($keys as $key) {
            $val = self::value($merged, $key);
            if ($val !== null) {
                return $val;
            }
        }
        return null;
    }

    /**
     * @param array<string, string> $merged
     */
    private static function value(array $merged, string $key): ?string
    {
        if (!array_key_exists($key, $merged)) {
            return null;
        }
        $val = trim($merged[$key]);
        return $val === '' ? null : $val;
    }

    /**
     * @param array<string, string> $merged
     */
    private static function intValue(array $merged, string $key, int $default): int
    {
        $val = self::value($merged, $key);
        return $val !== null && ctype_digit($val) ? (int) $val : $default;
    }
}
