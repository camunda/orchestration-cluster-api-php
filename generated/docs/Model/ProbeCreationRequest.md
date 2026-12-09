# ProbeCreationRequest

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**probeId** | **string** | The probe ID, as the worker registered it: 1 to 256 characters, without whitespace, and not &#x60;*&#x60;. The engine matches it to the probe IDs of polling workers by exact equality. |
**input** | **string** | A FEEL expression that evaluates to a context: the question for the worker, whose shape the worker of the probe ID defines. References to &#x60;camunda.vars&#x60; and &#x60;camunda.secrets&#x60; follow the rules of input mappings. |
**tenantId** | **string** | The tenant of the probe. Required with multi-tenancy. | [optional]
**requestTimeout** | **int** | How long to wait for an answer, in milliseconds, from 0 to 30000. With &#x60;0&#x60; or absent, the cluster&#39;s request timeout is used, capped at 30000. | [optional]

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
