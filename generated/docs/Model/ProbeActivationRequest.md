# ProbeActivationRequest

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**probeIds** | **string[]** | The probe IDs to collect probes for: 1 to 100 distinct values, each 1 to 256 characters, without whitespace, and not &#x60;*&#x60;. Probe IDs on which the caller lacks the &#x60;ANSWER&#x60; permission are skipped. |
**worker** | **string** | The name of the worker, returned to the client in the answer. | [optional]
**maxProbesToActivate** | **int** | The maximum number of probes to collect with this request, at least 1. |
**requestTimeout** | **int** | How long to hold the request until a probe is collected, in milliseconds. With &#x60;0&#x60; or absent, the cluster&#39;s long polling timeout is used. With a value below &#x60;0&#x60;, long polling is off and the request returns at once, also when it collected no probe. | [optional]
**tenantIds** | **string[]** | A list of IDs of tenants for which to collect probes. | [optional]
**tenantFilter** | [**\Camunda\Orchestration\Api\Model\TenantFilterEnum**](TenantFilterEnum.md) | The tenant filtering strategy - determines whether to use provided tenant IDs or assigned tenant IDs from the authenticated principal&#39;s authorized tenants. | [optional] [default to TenantFilterEnum::PROVIDED]

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
