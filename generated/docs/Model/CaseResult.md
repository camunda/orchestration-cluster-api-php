# CaseResult

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**caseKey** | **string** | The unique key of the case. |
**processInstanceKey** | **string** | The key of the process instance the case runs in. |
**processDefinitionId** | **string** | The BPMN process id of the process definition the case belongs to. |
**tenantId** | **string** | The tenant ID of the case. |
**businessId** | **string** | The business id of the case, or &#x60;null&#x60; if none was provided. |
**title** | **string** | The title of the case, or &#x60;null&#x60; if it has none. |
**state** | [**\Camunda\Orchestration\Api\Model\CaseStateEnum**](CaseStateEnum.md) | The state of the case. |
**stages** | [**\Camunda\Orchestration\Api\Model\CaseStageResult[]**](CaseStageResult.md) | The stages of the case with their state and the stage graph. |

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
