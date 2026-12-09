# Camunda\Orchestration\Api\CaseApi

All URIs are relative to http://localhost:8080/v2, except if the operation defines another base path.

| Method | HTTP request | Description |
| ------------- | ------------- | ------------- |
| [**searchCases()**](CaseApi.md#searchCases) | **POST** /cases/search | Search cases |


## `searchCases()`

```php
searchCases($caseSearchQuery): \Camunda\Orchestration\Api\Model\CaseSearchQueryResult
```

Search cases

Search for cases based on given criteria. Each case is returned with its stages.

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


$apiInstance = new Camunda\Orchestration\Api\Api\CaseApi(
    // If you want use custom http client, pass your client which implements `GuzzleHttp\ClientInterface`.
    // This is optional, `GuzzleHttp\Client` will be used as default.
    new GuzzleHttp\Client(),
    $config
);
$caseSearchQuery = new \Camunda\Orchestration\Api\Model\CaseSearchQuery(); // \Camunda\Orchestration\Api\Model\CaseSearchQuery

try {
    $result = $apiInstance->searchCases($caseSearchQuery);
    print_r($result);
} catch (Exception $e) {
    echo 'Exception when calling CaseApi->searchCases: ', $e->getMessage(), PHP_EOL;
}
```

### Parameters

| Name | Type | Description  | Notes |
| ------------- | ------------- | ------------- | ------------- |
| **caseSearchQuery** | [**\Camunda\Orchestration\Api\Model\CaseSearchQuery**](../Model/CaseSearchQuery.md)|  | [optional] |

### Return type

[**\Camunda\Orchestration\Api\Model\CaseSearchQueryResult**](../Model/CaseSearchQueryResult.md)

### Authorization

[basicAuth](../../README.md#basicAuth), [bearerAuth](../../README.md#bearerAuth)

### HTTP request headers

- **Content-Type**: `application/json`
- **Accept**: `application/json`, `application/problem+json`

[[Back to top]](#) [[Back to API list]](../../README.md#endpoints)
[[Back to Model list]](../../README.md#models)
[[Back to README]](../../README.md)
