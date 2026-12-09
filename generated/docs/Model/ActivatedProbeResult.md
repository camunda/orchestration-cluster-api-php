# ActivatedProbeResult

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**probeKey** | **string** | The key to answer the probe with. |
**probeId** | **string** | The probe ID, to pick the handler when the worker polls several probe IDs. |
**worker** | **string** | The name of the worker that collected the probe. |
**deadline** | **int** | The deadline of the probe, as a UNIX epoch timestamp in milliseconds. An answer after it gets 404. |
**tenantId** | **string** | The ID of the tenant of the probe. |
**physicalTenantId** | **string** | The ID of the physical tenant that the activation request was routed to; the default physical tenant when the request did not specify one. |
**input** | **array<string,mixed>** | The evaluated input, with the values of its secrets injected. |
**secretPointers** | **string[]** | The JSON pointers (RFC 6901) of the &#x60;input&#x60; values into which the engine injected a secret value; empty when none. Remove these values from logs and error messages. |

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
