# Camunda Orchestration Cluster API – PHP SDK (Technical Preview)

<!-- WARNING: The content and specific structure of this file drives Docusaurus generation in camunda-docs. Also, code examples are injected during build. Please refer to AGENTS.md before editing. -->
<!-- docs:cut:start -->
[![Packagist Version](https://img.shields.io/packagist/v/camunda8/orchestration-cluster-api)](https://packagist.org/packages/camunda8/orchestration-cluster-api)
[![PHP Version](https://img.shields.io/packagist/php-v/camunda8/orchestration-cluster-api)](https://packagist.org/packages/camunda8/orchestration-cluster-api)
<!-- docs:cut:end -->

A fully typed PHP client for the [Camunda 8 Orchestration Cluster REST API](https://docs.camunda.io/docs/apis-tools/camunda-api-rest/camunda-api-rest-overview/). Fully compliant with the Camunda OpenAPI spec, with a hand-written runtime for authentication, configuration, and job workers.

- **Sync and async** — `CamundaClient` (synchronous) and `CamundaAsyncClient` (promise-based)
- **Semantic value objects** — distinct types for every identifier, checked at `PHPStan` level `max`
- **Zero-config** — reads `CAMUNDA_*` environment variables (12-factor style)
- **Job workers** — long-poll workers with optional `pcntl` process forking
- **OAuth & Basic auth** — pluggable authentication with automatic token management
- **PSR standards** — PSR-4 autoloading, PSR-18/PSR-7 HTTP via Guzzle

## Support status

This is a **Technical Preview** of the PHP client for the Camunda 8 Orchestration Cluster
API, provided for evaluation and feedback. It gives you a stable foundation to build on
now, with a clear path to full support: we do not intend to make breaking changes to the
application integration surface, but we do not guarantee that we will not. The SDK will
become fully supported with an SLA in a future release.

We don't anticipate major changes — and
[your feedback](https://github.com/camunda/orchestration-cluster-api-php/issues) is what
helps close that gap.

> As a Technical Preview, the API surface may still evolve before it is declared fully
> supported. Pin a specific version if you need stability.

## Installing the SDK to your project

### Requirements

- PHP 8.2 or later
- [Composer](https://getcomposer.org/)
- `ext-json`; `ext-pcntl` is optional (enables forked job workers); `ext-curl` is required (needed for post-quantum TLS, see below)

### Stable release (recommended for production)

The stable version tracks the latest supported Camunda server release.

```bash
composer require camunda8/orchestration-cluster-api
```

### Versioning

This SDK has a different release cadence from the Camunda server. The major version of the SDK signals a 1:1 type coherence with the server API for a Camunda minor release.

SDK version `n.y.z` → server version `8.n`, so the type surface of SDK version `10.y.z` matches the API surface of Camunda `8.10`.

Using the matching SDK major version for the server minor version provides the strongest guarantees about runtime reliability.

## Using the SDK

The SDK provides two clients with matching surfaces:

- **`CamundaClient`** — synchronous. Every method blocks until the response arrives. Use it in scripts, CLI tools, and traditional request/response applications.
- **`CamundaAsyncClient`** — asynchronous. Every operation returns a Guzzle `PromiseInterface`. Use it when you want to issue concurrent requests.

<!-- snippet-source: examples/readme.php | regions: ReadmeSyncClient -->
```php
function readme_sync_client(): void
{
    $client = CamundaClient::fromEnvironment();

    $result = $client->deployResourcesFromFiles(__DIR__ . '/resources/order-process.bpmn');
    // ...
}
```

<!-- snippet-source: examples/readme.php | regions: ReadmeAsyncClient -->
```php
function readme_async_client(): void
{
    $client = CamundaAsyncClient::fromEnvironment();

    $client->deployResourcesFromFilesAsync(__DIR__ . '/resources/order-process.bpmn')
        ->then(static function ($result): void {
            // handle the DeploymentResult once the request resolves
        })
        ->wait();
}
```

### Parallel async reads

<!-- snippet-source: examples/readme.php | regions: ReadmeParallelAsyncReads -->
```php
function parallel_async_reads(CamundaAsyncClient $client): void
{
    // Requests are issued before either promise is awaited.
    $topologyPromise = $client->getTopology();
    $definitionsPromise = $client->searchProcessDefinitions();

    $topology = $topologyPromise->wait();
    $definitions = $definitionsPromise->wait();

    if ($topology instanceof TopologyResponse) {
        printf("Connected to %d broker(s).\n", count($topology->getBrokers()));
    }
    if ($definitions instanceof ProcessDefinitionSearchQueryResult) {
        printf("Found %d process definitions.\n", count($definitions->getItems()));
    }
}
```

## Semantic Types

The SDK uses distinct value objects for identifiers like `ProcessDefinitionId`, `ProcessInstanceKey`, `JobKey`, `TenantId`, and so on, defined in the `Camunda\Orchestration\Semantic` namespace.

### Why they exist

Camunda's API has many operations that accept string keys. Without semantic types it is easy to accidentally pass a process-instance key where a process-definition id is expected. When everything is a `string`, static analysis cannot help you.

Semantic types make these identifiers **distinct at the type level**. PHPStan flags an error if you pass the wrong identifier type, catching bugs before runtime. Each value object validates its format on construction and implements `Stringable` and `JsonSerializable`, so it serializes transparently to and from JSON.

### How to use them

<!-- snippet-source: examples/readme.php | regions: ReadmeSemanticTypes -->
```php
function readme_semantic_types(): void
{
    // Identifiers are distinct value objects — you cannot accidentally pass a
    // process-definition id where a tenant id is expected.
    $instruction = (new ProcessInstanceCreationInstructionById())
        ->setProcessDefinitionId(ProcessDefinitionId::of('order-process'))
        ->setVariables(['orderId' => 'ORD-42']);

    // Value objects validate their format on construction and stringify cleanly.
    $definitionId = new ProcessDefinitionId('order-process');
    echo (string) $definitionId, "\n";
}
```

When you construct a model from an array, raw strings are automatically lifted into their semantic value objects, so you can stay ergonomic where you want to.

## Configuration

### Zero-config from the environment

The client reads the standard `CAMUNDA_*` environment variables and auto-detects the authentication strategy (`NONE`, `BASIC`, `OAUTH`, or `BEARER`).

<!-- snippet-source: examples/readme.php | regions: ReadmeZeroConfig -->
```php
function readme_zero_config(): void
{
    // Reads CAMUNDA_REST_ADDRESS and auto-detects the auth strategy from the
    // ambient environment (NONE / BASIC / OAUTH / BEARER).
    $client = CamundaClient::fromEnvironment();
}
```

### Programmatic configuration

<!-- snippet-source: examples/readme.php | regions: ReadmeProgrammaticConfig -->
```php
function readme_programmatic_config(): void
{
    $config = new CamundaConfiguration(
        restAddress: 'https://my-cluster.example.com/v2',
        authStrategy: 'OAUTH',
        clientId: 'my-client-id',
        clientSecret: 'my-client-secret',
    );

    $client = CamundaClient::fromConfiguration($config);
}
```

### Basic auth

<!-- snippet-source: examples/readme.php | regions: ReadmeBasicAuth -->
```php
function readme_basic_auth(): void
{
    $client = CamundaClient::fromEnvironment([
        'CAMUNDA_AUTH_STRATEGY' => 'BASIC',
        'CAMUNDA_BASIC_AUTH_USERNAME' => 'demo',
        'CAMUNDA_BASIC_AUTH_PASSWORD' => 'demo',
    ]);
}
```

### Static bearer token: connecting to a remote Nano (>= 0.16.0)

Nano 0.16.0 and later listen on loopback only by default. To expose the server on another address, start it with `NANOBPM_API_TOKEN=<token>`; every request from a non-loopback client must then carry `Authorization: Bearer <token>`. Set `CAMUNDA_AUTH_STRATEGY=BEARER` and `CAMUNDA_BEARER_TOKEN` to the same token, and the SDK sends it on every request, including the topology probe. The token is static and never refreshed. If `CAMUNDA_AUTH_STRATEGY` is unset and `CAMUNDA_BEARER_TOKEN` is the only credential set, `BEARER` is selected automatically. `BEARER` without a token is a configuration error when the client is built.

```sh
# Server side: start Nano bound to a non-loopback address with NANOBPM_API_TOKEN=my-nano-api-token
# Client side:
export CAMUNDA_REST_ADDRESS=https://nano.example.com:8080
export CAMUNDA_BEARER_TOKEN=my-nano-api-token
```

<!-- snippet-source: examples/readme.php | regions: ReadmeBearerAuth -->
```php
function readme_bearer_auth(): void
{
    // Remote Nano (>= 0.16.0) started with NANOBPM_API_TOKEN=<token>: send the same
    // token as a static bearer token. Setting only CAMUNDA_BEARER_TOKEN also selects BEARER.
    $client = CamundaClient::fromEnvironment([
        'CAMUNDA_REST_ADDRESS' => 'https://nano.example.com:8080',
        'CAMUNDA_AUTH_STRATEGY' => 'BEARER',
        'CAMUNDA_BEARER_TOKEN' => 'my-nano-api-token',
    ]);
}
```

### Loading a `.env` file

Set `CAMUNDA_LOAD_ENVFILE=true` to read `.env` in the working directory, or set
it to an explicit path. This optional capability requires
[`vlucas/phpdotenv`](https://packagist.org/packages/vlucas/phpdotenv).

<!-- snippet-source: examples/readme.php | regions: ReadmeEnvFileClient -->
```php
function env_file_client(): CamundaClient
{
    // Set CAMUNDA_LOAD_ENVFILE=true (or a path) before starting PHP. Real
    // environment variables and explicit overrides still take precedence.
    return CamundaClient::fromEnvironment();
}
```

### Mutual TLS

<!-- snippet-source: examples/readme.php | regions: ReadmeMtlsClient -->
```php
function mtls_client(): CamundaClient
{
    return CamundaClient::fromConfiguration(new CamundaConfiguration(
        restAddress: 'https://my-cluster.example.com/v2',
        authStrategy: 'OAUTH',
        clientId: 'my-client-id',
        clientSecret: 'my-client-secret',
        mtlsCertPath: '/run/secrets/client.crt',
        mtlsKeyPath: '/run/secrets/client.key',
        mtlsCaPath: '/run/secrets/cluster-ca.pem',
    ));
}
```

#### Key strength (CNSA 1.0)

For mTLS client keys and private CAs, use **ECDSA P-384 or RSA-3072 and up** (CNSA 1.0).
Chrome stops trusting TLS chains with an ECDSA P-256 CA key from 2027-03-15, so treat
P-256 as deprecated. When the configured client certificate, client key or CA bundle
holds an EC P-256 key or an RSA key under 3072 bits, the SDK raises one `E_USER_WARNING`
naming the key type (silenced by `CAMUNDA_SDK_LOG_LEVEL=error`). It never rejects the
material: the SDK keeps connecting to every Camunda 8 cluster, whatever chain the server
presents, P-256 included. It also deliberately does not pin TLS groups, so the hybrid
post-quantum key exchange `X25519MLKEM768` is negotiated when available (see below).

### Post-quantum TLS

The SDK does not configure TLS groups, curves, cipher suites or protocol versions. Guzzle
uses libcurl, so the TLS library your PHP curl extension is linked against decides what is
negotiated. To negotiate the hybrid post-quantum key exchange `X25519MLKEM768` with a
server that offers it, libcurl must be built against **OpenSSL 3.5 or later** or
**GnuTLS 3.8.9 or later** (GnuTLS 3.8.8 had experimental support). GnuTLS also needs a
build with post-quantum support enabled (through liboqs or leancrypto), so its version
alone does not confirm it. Without a PQ-capable library, libcurl falls back to classical
key exchange.

Check which TLS library your runtime uses:

```sh
php -r 'echo curl_version()["ssl_version"], PHP_EOL;'
```

For example, `OpenSSL/3.5.0` can negotiate the hybrid; `OpenSSL/3.0.13` cannot.

If you supply your own Guzzle client (see below) or pass curl options such as
`CURLOPT_SSL_EC_CURVES`, `CURLOPT_SSL_CIPHER_LIST`, `CURLOPT_SSLVERSION` or Guzzle's
`crypto_method`, you can restrict the key-exchange groups and silently disable
post-quantum TLS. The SDK's own code is checked in CI so that it never pins these.

### Custom Guzzle middleware

<!-- snippet-source: examples/readme.php | regions: ReadmeCustomHttpClient -->
```php
function custom_http_client(CamundaConfiguration $configuration): CamundaClient
{
    // Supplying a Guzzle client replaces the SDK-built stack. Add the SDK auth
    // middleware and any proxy, tracing, or mTLS options your application needs.
    $stack = HandlerStack::create();
    $stack->push(new AuthMiddleware(AuthProviderFactory::fromConfiguration($configuration)), 'camunda_auth');

    return CamundaClient::fromConfiguration(
        $configuration,
        new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
    );
}
```

### Retry and backoff

The SDK-built HTTP client retries transient failures with exponential backoff and full jitter. Option names, environment variables and defaults match the JS SDK:

<!-- snippet-source: examples/readme.php | regions: ReadmeRetryConfig -->
```php
function retry_config_client(): CamundaClient
{
    // Same options and defaults as the JS SDK: 3 attempts, 100 ms base delay, 2 s cap.
    // Equivalent environment variables: CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS,
    // CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS and CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS.
    return CamundaClient::fromConfiguration(new CamundaConfiguration(
        restAddress: 'https://my-cluster.example.com/v2',
        authStrategy: 'NONE',
        httpRetryMaxAttempts: 5,
        httpRetryBaseDelayMs: 200,
        httpRetryMaxDelayMs: 5_000,
    ));
}
```

What is retried:

- **HTTP 429**, always.
- **HTTP 503 and 500 that signal broker backpressure** (problem `title` or, for 500, `detail` containing `RESOURCE_EXHAUSTED`). Any other 500 or 503 is returned after a single request, as before (job commands differ: see below).
- **Connection failures** (no response received), for idempotent methods only (`GET`, `HEAD`, `PUT`, `DELETE`, `OPTIONS`). A transport failure on a `POST` may have happened after the cluster accepted the command, so it is never replayed.

**Initiating calls fail fast on backpressure.** `createProcessInstance`, `createDeployment` (deploy resource), `publishMessage` and `broadcastSignal` start new work, so the SDK does not queue them behind a hidden retry loop. By default a 429 or 503 response is sent **once** and raises `Camunda\Orchestration\Exception\BackpressureException` (an `ApiException`, distinct from `RetryExhaustedException`; `getCode()` is the status, `getAttempts()` is `1`). Your code decides whether and when to try again. Set `CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE=on` (or `retryInitiationBackpressure: true` on `CamundaConfiguration`) to retry them with the same `CAMUNDA_SDK_HTTP_RETRY_*` backoff and attempt limit instead; when that budget is spent they still raise `BackpressureException`. Other errors from these calls (including 500) are returned after one request. This follows the shared SDK contract (`initiate.fail-fast` / `initiate.retry-backpressure`, https://github.com/camunda/orchestration-cluster-api-ada/issues/99).

**Job commands** (`completeJob`, `failJob`, `throwJobError`) are not idempotent: if a command was applied but its response was lost, a retry gets `404 Job not found`. They follow one rule, shared by all Camunda SDKs. The HTTP layer retries them only when the server says the command was **not** applied: HTTP 429, any HTTP 503, or a connection failure before the request was sent (connection refused, DNS, TLS handshake). After an **unknown** outcome (504, 502, 500, a read timeout or a connection reset after the request was sent), whether the command is sent again depends on whether it is fenced by a job lease token:

| Command | Lease token present | No lease token |
|---|---|---|
| `completeJob` | Retry not-applied and unknown | Retry not-applied and unknown |
| `failJob` | Retry not-applied and unknown | Retry not-applied only (default); unknown is governed by the switch below |
| `throwJobError` | Retry not-applied and unknown | Same as `failJob` |

These retries use the same attempt limit and backoff with jitter as other HTTP retries (`CAMUNDA_SDK_HTTP_RETRY_*`). A lease token makes a retry idempotent: if the first attempt landed, the retry is rejected. `completeJob` is always safe to retry, because the handler's side effects are done and complete only reports them; if a retry lands after another worker re-activated the job, that worker gets `404` on its own complete, which is ordinary at-least-once behaviour. A `failJob`/`throwJobError` without a token is different: once the lease has expired, another worker may hold the job, and a late retry would fail it or send the process down the error path while that worker is mid-job.

On a retry, `404` (the first attempt landed, or the job is gone) counts as done and is logged at debug; `409` on a leased command (the job was re-activated, so the token is stale) counts as done and is logged at info. Neither is an error. When the retries are exhausted, `JobWorker` does **not** send a `failJob` (the cluster is unreachable, so it would fail the same way). It logs one warning ("job <key>: <command> outcome unknown after N attempts; the job may have completed, otherwise it will time out and be re-activated") and carries on with the next job. A `failJob` is only ever sent for an error thrown by the handler's own code, never for a failure of a job command. A `404` on a first attempt is logged as a warning ("job not found (already completed, failed or timed out)"), without a stack trace, and is still reported as a failed action. Warnings go to the `logger` (a PSR-3 `LoggerInterface`) passed in `JobWorkerOptions`, or to `error_log()` when none is set.

**The unfenced fail/throwError switch.** `CAMUNDA_JOB_COMMAND_RETRY_UNFENCED` (or the same key passed to `CamundaClient::fromEnvironment([...])`, or `unfencedFailAndError` on `JobWorkerOptions`) takes two values. `off` (the default) never retries a `failJob`/`throwJobError` without a lease token after an unknown outcome. `within-lease` retries it, but only while this worker can still hold the job's lease: retries stop at the job's `deadline` minus `CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS` (default 2000; `leaseMarginMs` on `JobWorkerOptions`). The trade-off: before the deadline no other worker can hold the job, so a retry that lands only brings the job's next attempt forward, while after the deadline a late retry could hit another worker's activation; `within-lease` takes the benefit and stops before the risk. Precedence: the worker option, then the client configuration, then the environment, then `off`.

Jobs activated without `withLease` are unfenced, so the default leaves their `failJob` behaviour unchanged. To fence them, pass `withLease: true` in `JobWorkerOptions` (Camunda 8.10+): the worker then sends the job's `jobLeaseToken` on every complete, fail and throw-error command, as does the `JobActionClient` returned by `$client->jobActions($job)` for jobs you activate yourself. A leased job rejects commands without the token, so when you send a job command by key, set `jobLeaseToken` on the request. In every case a job may be handled more than once (at-least-once delivery), so **handlers must be idempotent**.

The wait before retry `n + 1` is a random value between 0 and `min(CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS * 2^(n-1), CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS)`. When the response carries a usable `Retry-After` header the wait is raised to at least that value (bounded at 60 seconds). Set `CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS=1` to disable retry.

When every attempt fails, the SDK throws `RetryExhaustedException`, a subclass of `ApiException`. `getCode()` is the HTTP status of the final attempt (`0` if the final attempt received no response), the response headers and body are those of the final response, and `getAttempts()` reports how many requests were sent:

<!-- snippet-source: examples/readme.php | regions: ReadmeRetryExhausted -->
```php
function retry_exhausted(CamundaClient $client): void
{
    try {
        $client->completeJob('2251799813686200');
    } catch (RetryExhaustedException $e) {
        // The final status (429 here) and the number of requests actually sent.
        error_log(sprintf('gave up with HTTP %d after %d attempts', $e->getCode(), $e->getAttempts()));
    }
}
```

Notes:

- **Job activation is not retried inside the long poll.** `JobWorker` activation requests (`POST /jobs/activation`) are sent exactly once; a failed activation surfaces to the worker loop as it always has. Retrying inside a long poll would hold it open for several times its request timeout.
- **A Guzzle client you supply is not modified.** Retry is part of the SDK-built client only. Push `RetryMiddleware` onto your own handler stack to get the same behaviour:

<!-- snippet-source: examples/readme.php | regions: ReadmeRetryCustomHttpClient -->
```php
function custom_http_client_with_retry(CamundaConfiguration $configuration): CamundaClient
{
    // A client you supply is not wrapped by the SDK: push the retry middleware yourself
    // if you want the same behaviour.
    $stack = HandlerStack::create();
    // Push retry before auth so that every attempt picks up a fresh auth header.
    $stack->push(new RetryMiddleware(maxAttempts: 3, baseDelayMs: 100, maxDelayMs: 2_000), 'camunda_retry');
    $stack->push(new AuthMiddleware(AuthProviderFactory::fromConfiguration($configuration)), 'camunda_auth');

    return CamundaClient::fromConfiguration(
        $configuration,
        new GuzzleClient(['handler' => $stack, 'http_errors' => false]),
    );
}
```

### Credentials in debug output

`CamundaConfiguration` redacts `clientSecret`, `basicAuthPassword`, `bearerToken` and `mtlsKeyPassphrase` on the debug surfaces PHP lets an object intercept: `var_dump()` and `print_r()`, which both honour `__debugInfo()`, and `json_encode()`, which uses the configuration's `JsonSerializable` implementation. A credential that is set shows as `***`; one that is not set stays `null`. `CamundaClient` and `CamundaAsyncClient` do the same on `var_dump()` and `print_r()` and additionally summarise their Guzzle client by class name, because its options carry the mTLS key passphrase. The clients have no public properties, so `json_encode()` of a client contains no credentials either. Reading `$config->clientSecret` in your own code still returns the real value.

Two surfaces are exceptions, and **both still print credentials**:

- `var_export()` builds a `__set_state()` literal from the object's properties with no hook to intercept, and it exports private and protected properties just the same, so no change of property visibility would alter that.
- Symfony's VarDumper does not use `__debugInfo()` as the source of the values it shows: it dumps the object's real properties (checked with `symfony/var-dumper` 7.4, where `$config->clientSecret` appears in clear text next to the redacted debug view). That covers Symfony's `dump()` and `dd()` and Laravel's `dump()` and `dd()`, which are built on it, so debug pages and error screens that use them can show a credential.

Do not pass a configuration or client object to either, and keep their output out of log context.

### Supported environment variables

<!-- BEGIN_CONFIG_REFERENCE -->

| Variable | Default | Description |
| --- | --- | --- |
| `CAMUNDA_REST_ADDRESS` | `http://localhost:8080/v2` | Cluster REST endpoint. `/v2` is appended automatically when absent. |
| `ZEEBE_REST_ADDRESS` | — | Legacy alias for `CAMUNDA_REST_ADDRESS` (used only when the latter is unset). |
| `CAMUNDA_AUTH_STRATEGY` | — | `NONE`, `BASIC`, `OAUTH`, or `BEARER`. Auto-detected from the supplied credentials when unset (`BEARER` only when `CAMUNDA_BEARER_TOKEN` is the sole credential set). |
| `CAMUNDA_CLIENT_ID` | — | OAuth client id. |
| `CAMUNDA_CLIENT_SECRET` | — | OAuth client secret. |
| `CAMUNDA_CLIENT_AUTH_CLIENTID` | — | Legacy alias for `CAMUNDA_CLIENT_ID`. |
| `CAMUNDA_CLIENT_AUTH_CLIENTSECRET` | — | Legacy alias for `CAMUNDA_CLIENT_SECRET`. |
| `CAMUNDA_OAUTH_URL` | `https://login.cloud.camunda.io/oauth/token` | OAuth token endpoint. |
| `CAMUNDA_TOKEN_AUDIENCE` | `zeebe.camunda.io` | OAuth token audience. |
| `CAMUNDA_BASIC_AUTH_USERNAME` | — | Basic-auth username. |
| `CAMUNDA_BASIC_AUTH_PASSWORD` | — | Basic-auth password. |
| `CAMUNDA_BEARER_TOKEN` | — | Static bearer token sent as `Authorization: Bearer <token>` on every request when `CAMUNDA_AUTH_STRATEGY=BEARER` (e.g. a remote Nano server's `NANOBPM_API_TOKEN`). Never refreshed. Redacted in configuration dumps. |
| `CAMUNDA_TENANT_ID` | — | Default tenant id applied to tenant-scoped commands when the caller passes none (`<default>` when unset). |
| `CAMUNDA_TENANT_IDS` | — | Comma-separated default tenant ids (e.g. for job activation). |
| `CAMUNDA_SDK_LOG_LEVEL` | `warn` | SDK log level (`error`, `warn`, `info`, `debug`). |
| `CAMUNDA_WORKER_MAX_CONCURRENT_JOBS` | `32` | Default maximum number of jobs a worker activates at once. |
| `CAMUNDA_WORKER_TIMEOUT` | `60000` | Default job activation timeout, in milliseconds. |
| `CAMUNDA_WORKER_REQUEST_TIMEOUT` | `10000` | Default long-poll request timeout, in milliseconds. |
| `CAMUNDA_WORKER_NAME` | — | Default worker name reported when activating jobs. |
| `CAMUNDA_SDK_HTTP_RETRY_MAX_ATTEMPTS` | `3` | Maximum total HTTP attempts (including the first) for transient failures: 429, broker backpressure (`RESOURCE_EXHAUSTED` on 500/503) and, for idempotent methods, connection failures. `1` disables retry. Applies to the SDK-built HTTP client only; the job-activation long poll is never retried. |
| `CAMUNDA_SDK_HTTP_RETRY_BASE_DELAY_MS` | `100` | Base delay in milliseconds for exponential backoff with full jitter between HTTP retries. A `Retry-After` header raises the wait to at least the server value (capped at 60 seconds). |
| `CAMUNDA_SDK_HTTP_RETRY_MAX_DELAY_MS` | `2000` | Maximum delay cap in milliseconds for HTTP retry backoff. |
| `CAMUNDA_JOB_COMMAND_RETRY_UNFENCED` | `off` | Whether `failJob`/`throwError` without a job lease token are retried after an unknown outcome (504, timeout, reset after send). `off`: never. `within-lease`: only until the job deadline minus `CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS`. Leased commands and `completeJob` are always retried. A job worker option overrides it. |
| `CAMUNDA_JOB_COMMAND_RETRY_LEASE_MARGIN_MS` | `2000` | Safety margin in milliseconds before the job deadline at which `within-lease` retries stop. |
| `CAMUNDA_SDK_INITIATION_RETRY_BACKPRESSURE` | `off` | Whether initiating calls (`createProcessInstance`, `deployResource`, `publishMessage`, `broadcastSignal`) are retried on HTTP 429 / 503. `off`: they are sent once and raise `BackpressureException`, so the SDK never queues work on the producer path. `on`: they are retried with the `CAMUNDA_SDK_HTTP_RETRY_*` backoff and budget, and raise `BackpressureException` when it is spent. |
| `CAMUNDA_MTLS_CERT_PATH` | — | Path to the client certificate for mutual TLS. Use ECDSA P-384 or RSA-3072+ keys (CNSA 1.0); P-256 or RSA under 3072 bits logs a warning but still connects. |
| `CAMUNDA_MTLS_KEY_PATH` | — | Path to the client private key for mutual TLS. Use ECDSA P-384 or RSA-3072+ (CNSA 1.0). |
| `CAMUNDA_MTLS_CA_PATH` | — | Path to the CA bundle used to verify the server certificate. For a private CA use ECDSA P-384 or RSA-3072+ (Chrome distrusts P-256 CA keys from 2027-03-15); the SDK still accepts any chain. |
| `CAMUNDA_MTLS_KEY_PASSPHRASE` | — | Passphrase protecting the mTLS client key, if any. |
| `CAMUNDA_LOAD_ENVFILE` | — | Load configuration from a `.env` file. Set to `true` or a file path. |

<!-- END_CONFIG_REFERENCE -->

## Deploying resources

Pass a readable filesystem path for every BPMN, DMN, or Form resource. Anchor
paths with `__DIR__` so deployment is independent of the shell's current
working directory. The repository includes [runnable deployment
resources](examples/resources/); replace those paths with your application's
models.

<!-- snippet-source: examples/readme.php | regions: ReadmeDeployResources -->
```php
function readme_deploy_resources(): void
{
    $client = CamundaClient::fromEnvironment();

    $result = $client->deployResourcesFromFiles(
        __DIR__ . '/resources/order-process.bpmn',
        __DIR__ . '/resources/pricing.dmn',
    );
    // $result is a DeploymentResult (or ProblemDetail on a handled error).
}
```

`deployResourcesFromFiles()` returns a `DeploymentResult` on success and a
`ProblemDetail` for a handled API error. It throws a `ConfigurationException`
when a local resource path cannot be read.

## Job workers

A job worker long-polls for jobs of a given type and dispatches each to your handler. Returning an array auto-completes the job with those variables; you can also complete, fail, or raise a BPMN error explicitly via the handler's `JobActionClient`.

<!-- snippet-source: examples/readme.php | regions: ReadmeJobWorker -->
```php
function readme_job_worker(): void
{
    $client = CamundaClient::fromEnvironment();

    $worker = $client->createJobWorker(new JobWorkerOptions(
        type: 'payment-processing',
        maxJobs: 5,
        timeoutMs: 30_000,
    ));

    $worker->run(function (ActivatedJobResult $job, JobActionClient $action): array {
        // ... perform the work ...
        return ['status' => 'paid'];
    });
}
```

When `ext-pcntl` is available and `forked: true` is set, each job is processed in its own child process, bounded to `maxJobs` concurrent children.

Each child builds its own HTTP client before it runs the handler, so children never share the parent's keep-alive connections. With `ext-posix` also loaded, a child ends without running the parent's destructors; without it the child falls back to `exit()`, which runs them, so install `ext-posix` alongside `ext-pcntl` for forked mode. If your handler makes further API calls, use `$action->client()`: in forked mode that is the child's own client. A `CamundaClient` captured from the parent would send its requests over the parent's connection, where concurrent children read each other's responses. For clients that have an HTTP client factory (those built with `CamundaClient::fromEnvironment()` or `fromConfiguration()` without a custom HTTP client, or with a factory passed as the third constructor argument), the SDK detects this: the first time such a client is used in a process other than the one that built it, it raises one `E_USER_WARNING` (per client, per process) naming the fix, and the request still goes ahead. If you pass your own Guzzle client without a factory (`new CamundaClient($config, $guzzle)` or `fromEnvironment([], $guzzle)`), children keep using the client you passed and the warning is not raised — pass a factory as the third constructor argument (`new CamundaClient($config, $guzzle, fn () => new GuzzleClient(...))`) to give each child its own transport and enable the check.

### Tenants

By default a worker activates jobs for the client's configured tenants (`CAMUNDA_TENANT_IDS` or `CAMUNDA_TENANT_ID`, else `<default>`). Pass `tenantIds: ['acme']` in `JobWorkerOptions` to choose others. To activate jobs for every tenant assigned to the authenticated principal, pass `tenantFilter: TenantFilterEnum::ASSIGNED` (from `Camunda\Orchestration\Api\Model`); tenant ids are not used in that case.

### When a handler throws

If your handler throws, the worker catches the `Throwable` and fails the job for you, then carries on: the remaining jobs of the batch are still dispatched and the poll loop keeps running, so one bad job never stops the worker.

What you can rely on:

- The job is failed with one retry consumed — `retries - 1`, floored at zero — so the broker schedules a retry while retries remain and creates an incident when they are exhausted. No retry back-off is set.
- The failure message is the exception class and its message. The stack trace is never sent to the broker.
- If your handler already completed the job, failed it, or raised a BPMN error before throwing, the worker leaves that terminal action alone and sends nothing further.
- Auto-completion is skipped for a job whose handler threw.

**Behaviour change:** the worker never sends an automatic terminal command for a job your handler already completed, failed, or raised a BPMN error for — whether through `$action` or a direct client call such as `client()->completeJob(...)`, and even when that command's outcome is unknown. A handler that calls `fail()` or `error()` and then returns normally is no longer auto-completed, and one that calls `fail()` and then throws gets no second `failJob`. The skip is logged at debug level on the worker's logger.

To choose the retry count, the back-off, the variables, or the message yourself, throw a `JobFailureException` (or call `$action->fail(...)`). To raise a BPMN error from a throw, use `JobBpmnErrorException`.

### Job outcome options

Every field of the `failJob`, `throwJobError` and `completeJob` requests can be set from a handler. The worker adds only the `jobLeaseToken`.

- `throw new JobFailureException($message, retries:, retryBackOffMs:, variables:)` fails the job. With `retries` omitted, one retry is consumed.
- `throw new JobBpmnErrorException($errorCode, $message, $variables)` raises a BPMN error.
- `$action->complete($variables, result:, businessId:)` completes with a job result (user task or ad-hoc sub-process) and a business id. A callable handler may also return a `JobCompletionRequest`.
- `$action->completeWith()`, `failWith()` and `errorWith()` take the generated request models directly.

<!-- snippet-source: examples/readme.php | regions: ReadmeJobOutcomeOptions -->
```php
function readme_job_outcome_options(CamundaClient $client): void
{
    $worker = $client->createJobWorker(new JobWorkerOptions(type: 'payment-processing'));

    $worker->run(function (ActivatedJobResult $job, JobActionClient $action): ?array {
        $variables = $job->getVariables();
        if (!isset($variables['paymentId'])) {
            // Raise a BPMN error, with variables for the catching event's scope.
            throw new JobBpmnErrorException('MISSING_PAYMENT_ID', 'No payment id.', ['reason' => 'missing']);
        }
        if (($variables['gatewayDown'] ?? false) === true) {
            // Fail with explicit retries, back-off and variables.
            throw new JobFailureException('Payment gateway down.', retries: 3, retryBackOffMs: 10_000, variables: ['attempted' => true]);
        }
        if ($job->getKind() === JobKindEnum::TASK_LISTENER) {
            // Complete with a job result and a business id.
            $action->complete(
                variables: ['reviewed' => true],
                result: (new JobResultUserTask())->setType('userTask')->setDenied(true)->setDeniedReason('Missing data'),
                businessId: 'order-42',
            );

            return null;
        }

        return ['paymentStatus' => 'approved'];
    });
}
```

Note that a job command whose outcome is unknown (500, 502, 504, or no response after the request was sent) is the exception: it is logged and the worker carries on, without a follow-up `failJob` (see [Retry and backoff](#retry-and-backoff)). Any other transport error raised while reporting the failure — for example broker backpressure on the fail call itself that outlasts the retries — still surfaces to the caller of `run()` or `pollOnce()`, exactly as a failing auto-completion does. The same holds when your handler calls `$action->complete()`, `fail()` or `error()` itself and that request fails: the worker surfaces the error rather than replacing the terminal action you asked for with one of its own.

In forked mode that last point works differently, because nothing crosses the process boundary. A handler exception is still turned into a job failure, in the child, before it exits. But a transport error while reporting the terminal action ends the child instead of reaching the parent: the child writes it to `STDERR`, the parent reaps it and polls on, and the job is left to its lease timeout. If your handler needs to observe its own transport failures, handle them inside the handler.

### Object-oriented handlers

<!-- snippet-source: examples/readme.php | regions: ReadmeObjectJobHandler -->
```php
final class PaymentJobHandler implements JobHandler
{
    public function handle(ActivatedJobResult $job, JobActionClient $action): ?array
    {
        $variables = $job->getVariables();
        if (!isset($variables['paymentId'])) {
            $action->error('MISSING_PAYMENT_ID', 'The payment job has no payment id.');
            return null;
        }

        return ['paymentStatus' => 'approved'];
    }
}

function object_job_handler(CamundaClient $client): void
{
    $worker = $client->createJobWorker(new JobWorkerOptions(type: 'process-payment'));
    $worker->run(new PaymentJobHandler());
}
```

### Job variables are untrusted input

Job variables and custom headers reach your handler through the cluster, but neither is shaped by your worker. Variables carry whatever is in scope for the task at activation — input supplied by whoever started the process instance, values written by earlier tasks, and data from any external caller along the way. Custom headers come from the deployed process model, so they are as trustworthy as your deployment pipeline and no more. Treat both as untrusted input.

What the SDK does:

- **Deserialization is JSON only.** Variables and custom headers are typed `array<string,mixed>` and are hydrated from `json_decode` alone. The top level is a PHP array; a nested JSON object arrives as a `stdClass`, a JSON array as a PHP array, and everything else as a scalar or `null`. No class is instantiated from the payload, and nothing in it reaches `unserialize()` or `eval()` — a string that looks like serialized PHP stays a string.
- **Nesting is bounded** at `json_decode`'s default depth of 512, applied to the whole response. A payload nested beyond that is rejected with an `ApiException` (`Error JSON decoding server response`) before your handler is called, so an over-deep payload cannot drive the SDK into unbounded recursion.
- **The SDK adds no variable content to its own output.** There is no logger in the SDK, and it never appends a payload to an exception message it raises: a failed activation reports the `title` and `detail` the cluster returned, nothing more. Note that those two fields are the server's text, passed through unredacted, and that a generated `ApiException` still carries the raw HTTP response body on `getResponseBody()` — for an activation response that body *is* the variables. Log the exception's message, not the whole exception, if variable values are sensitive in your deployment.
- **Each job gets its own objects.** Every dispatched job is given its own `ActivatedJobResult` and its own `JobActionClient`, and the variables handed to one handler call are a separate value from any other's, so no payload is shared or mutated across jobs. That is object isolation, not sandboxing: a stateful handler — properties, captured references, statics, globals — can still carry data from one job to the next, and forked mode separates jobs into processes for concurrency, not as a security boundary.

What the SDK does not do:

- **It enforces no payload size limit.** There is no cap on the byte size of an activation response or of an individual variable. Note where a cap has to go: the activation response is read into a string and decoded in full before any handler is dispatched, so a check inside your handler runs far too late to protect the worker's memory. A size limit must be imposed upstream — on the cluster, or in the HTTP layer, for example a Guzzle middleware on a custom client that rejects an over-large response before it is buffered. A handler-side check is still worth having against individual values you are about to act on; it is just not a defence against an over-large response.
- **It does not validate or sanitise content.** Type-checking, range-checking, schema validation, and escaping before use in SQL, a shell command, a file path or HTML are the handler author's responsibility. In particular, never use a variable value as a file path, a class name or a callable without checking it against a list you control.

## Accessing every operation

Every one of the 244 API operations is exposed as a method directly on the client — the
flat facade — so you rarely need to reach for an API group:

<!-- snippet-source: examples/readme.php | regions: ReadmeFlatFacade -->
```php
function readme_flat_facade(): void
{
    $client = CamundaClient::fromEnvironment();
    $instruction = new ProcessInstanceCreationInstructionById([
        'processDefinitionId' => 'order-process',
    ]);

    $topology = $client->getTopology();
    $result = $client->createProcessInstance($instruction);

    $async = CamundaAsyncClient::fromEnvironment();
    $async->getTopology()
        ->then(static function ($asyncTopology): void {
            // handle the asynchronous topology response
        })
        ->wait();
}
```

Beyond the ergonomic helpers and the flat facade, every API group is also reachable
through the typed `api()` accessor:

<!-- snippet-source: examples/readme.php | regions: ReadmeApiAccessor -->
```php
function readme_api_accessor(): void
{
    $client = CamundaClient::fromEnvironment();
    $instruction = new ProcessInstanceCreationInstructionById([
        'processDefinitionId' => 'order-process',
    ]);

    $processInstances = $client->api(ProcessInstanceApi::class);
    $result = $processInstances->createProcessInstance($instruction);
}
```

See the [`examples/`](examples/) directory for compilable, static-analysed usage of every REST API operation.

## Advanced runnable examples

The [`examples/advanced/`](examples/advanced/) directory contains self-verifying
local-cluster scenarios for a test drive, resilient worker behavior, idempotent
message correlation, and PHP process-forking.

## Live example showcase

With a disposable Camunda cluster already running, execute the six scenario
showcase and create its HTML proof report:

```sh
CAMUNDA_REST_ADDRESS=http://localhost:8080 \
CAMUNDA_AUTH_STRATEGY=NONE \
  make example-showcase
```

The showcase runs focused workflow scenarios for deployment, process lifecycle,
job workers, user tasks, incidents, message correlation, and management
operations. The report indexes every source-backed snippet alongside the live
scenario that demonstrates its API area. It intentionally performs mutations
and cluster-management requests; never run it against a shared, staging, or
production cluster.

Run one scenario with `make example-showcase SCENARIO=<name>`. Open
[`docs/example-validation.html`](docs/example-validation.html) after a run for
the six outcomes and a searchable gallery of all source-backed snippets.

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) and [AGENTS.md](AGENTS.md) for the development workflow, the generation pipeline, and the semantic-type machinery.

## License

Apache-2.0. See [LICENSE](LICENSE).
