# Camunda\Orchestration\Api\ProbeApi

All URIs are relative to http://localhost:8080/v2, except if the operation defines another base path.

| Method | HTTP request | Description |
| ------------- | ------------- | ------------- |
| [**activateProbes()**](ProbeApi.md#activateProbes) | **POST** /probes/activation | Activate probes (alpha) |
| [**answerProbe()**](ProbeApi.md#answerProbe) | **POST** /probes/{probeKey}/answer | Answer probe (alpha) |
| [**createProbe()**](ProbeApi.md#createProbe) | **POST** /probes | Create probe (alpha) |


## `activateProbes()`

```php
activateProbes($probeActivationRequest): \Camunda\Orchestration\Api\Model\ProbeActivationResult
```

Activate probes (alpha)

Collects probes of the given probe IDs for a worker, up to the requested maximum.  Like job activation, the request goes to every partition. When no probe is waiting, it is held until a probe of one of these probe IDs is created or until `requestTimeout`. Probe IDs on which the caller lacks the `ANSWER` permission are skipped. The worker answers each probe with `POST /v2/probes/{probeKey}/answer` before the probe's `deadline`.  This endpoint is an alpha feature and may be subject to change in future releases.

### Example

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');


// Configure HTTP basic authorization: basicAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()
              ->setUsername('YOUR_USERNAME')
              ->setPassword('YOUR_PASSWORD');

// Configure Bearer (JWT) authorization: bearerAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()->setAccessToken('YOUR_ACCESS_TOKEN');


$apiInstance = new Camunda\Orchestration\Api\Api\ProbeApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);
$probeActivationRequest = new \Camunda\Orchestration\Api\Model\ProbeActivationRequest(); // \Camunda\Orchestration\Api\Model\ProbeActivationRequest

try {
    $result = $apiInstance->activateProbes($probeActivationRequest);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling ProbeApi->activateProbes: ', $e->getMessage(), PHP_EOL;
}
```

### Parameters

| Name | Type | Description  | Notes |
| ------------- | ------------- | ------------- | ------------- |
| **probeActivationRequest** | [**\Camunda\Orchestration\Api\Model\ProbeActivationRequest**](../Model/ProbeActivationRequest.md)|  | |

### Return type

[**\Camunda\Orchestration\Api\Model\ProbeActivationResult**](../Model/ProbeActivationResult.md)

### Authorization

[basicAuth](../../README.md#basicAuth), [bearerAuth](../../README.md#bearerAuth)

### HTTP request headers

- **Content-Type**: `application/json`
- **Accept**: `application/json`, `application/problem+json`

[[Back to top]](#) [[Back to API list]](../../README.md#endpoints)
[[Back to Model list]](../../README.md#models)
[[Back to README]](../../README.md)

## `answerProbe()`

```php
answerProbe($probeKey, $probeAnswerRequest)
```

Answer probe (alpha)

Sends a worker's answer to a probe it collected, which ends the probe.  The body is one of three shapes, chosen by `outcome`: `OK` with the result in `data`, `UNSUPPORTED`, or `ERROR` with a `message`. The client that created the probe gets this answer with the name of the worker that collected the probe.  This endpoint is an alpha feature and may be subject to change in future releases.

### Example

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');


// Configure HTTP basic authorization: basicAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()
              ->setUsername('YOUR_USERNAME')
              ->setPassword('YOUR_PASSWORD');

// Configure Bearer (JWT) authorization: bearerAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()->setAccessToken('YOUR_ACCESS_TOKEN');


$apiInstance = new Camunda\Orchestration\Api\Api\ProbeApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);
$probeKey = 'probeKey_example'; // string | The key of the probe to answer.
$probeAnswerRequest = new \Camunda\Orchestration\Api\Model\ProbeOkAnswerRequest(); // \Camunda\Orchestration\Api\Model\ProbeAnswerRequest

try {
    $apiInstance->answerProbe($probeKey, $probeAnswerRequest);
} catch (Exception $e) {
    echo 'Exception when calling ProbeApi->answerProbe: ', $e->getMessage(), PHP_EOL;
}
```

### Parameters

| Name | Type | Description  | Notes |
| ------------- | ------------- | ------------- | ------------- |
| **probeKey** | **string**| The key of the probe to answer. | |
| **probeAnswerRequest** | [**\Camunda\Orchestration\Api\Model\ProbeAnswerRequest**](../Model/ProbeAnswerRequest.md)|  | |

### Return type

void (empty response body)

### Authorization

[basicAuth](../../README.md#basicAuth), [bearerAuth](../../README.md#bearerAuth)

### HTTP request headers

- **Content-Type**: `application/json`
- **Accept**: `application/problem+json`

[[Back to top]](#) [[Back to API list]](../../README.md#endpoints)
[[Back to Model list]](../../README.md#models)
[[Back to README]](../../README.md)

## `createProbe()`

```php
createProbe($probeCreationRequest): \Camunda\Orchestration\Api\Model\ProbeResult
```

Create probe (alpha)

Asks a worker a short question and waits for its answer in the same request.  The probe is routed on `probeId`: a worker that polls for this probe ID with `POST /v2/probes/activation` collects it and answers with `POST /v2/probes/{probeKey}/answer`. The engine evaluates `input` when the probe is created and injects the values of the secrets it references before a worker collects it.  The probe ends at its deadline, `requestTimeout` after the gateway received the request. Wait at least `requestTimeout` plus one second for the HTTP response, so that you get the reason the probe ended instead of a client-side timeout. With `requestTimeout` absent or `0`, the deadline uses the cluster's request timeout, capped at 30 seconds.  This endpoint is an alpha feature and may be subject to change in future releases.

### Example

```php
<?php
require_once(__DIR__ . '/vendor/autoload.php');


// Configure HTTP basic authorization: basicAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()
              ->setUsername('YOUR_USERNAME')
              ->setPassword('YOUR_PASSWORD');

// Configure Bearer (JWT) authorization: bearerAuth
$config = Camunda\Orchestration\Api\Configuration::getDefaultConfiguration()->setAccessToken('YOUR_ACCESS_TOKEN');


$apiInstance = new Camunda\Orchestration\Api\Api\ProbeApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);
$probeCreationRequest = new \Camunda\Orchestration\Api\Model\ProbeCreationRequest(); // \Camunda\Orchestration\Api\Model\ProbeCreationRequest

try {
    $result = $apiInstance->createProbe($probeCreationRequest);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling ProbeApi->createProbe: ', $e->getMessage(), PHP_EOL;
}
```

### Parameters

| Name | Type | Description  | Notes |
| ------------- | ------------- | ------------- | ------------- |
| **probeCreationRequest** | [**\Camunda\Orchestration\Api\Model\ProbeCreationRequest**](../Model/ProbeCreationRequest.md)|  | |

### Return type

[**\Camunda\Orchestration\Api\Model\ProbeResult**](../Model/ProbeResult.md)

### Authorization

[basicAuth](../../README.md#basicAuth), [bearerAuth](../../README.md#bearerAuth)

### HTTP request headers

- **Content-Type**: `application/json`
- **Accept**: `application/json`, `application/problem+json`

[[Back to top]](#) [[Back to API list]](../../README.md#endpoints)
[[Back to Model list]](../../README.md#models)
[[Back to README]](../../README.md)
