# CaseStageResult

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**elementId** | **string** | The BPMN element id of the stage. |
**name** | **string** | The name of the stage, or an empty string if it has none. |
**start** | **bool** | Whether the case can start with this stage. |
**alternative** | **bool** | Whether the stage is marked as alternative, that is, off the main path of the case. |
**state** | [**\Camunda\Orchestration\Api\Model\CaseStageStateEnum**](CaseStageStateEnum.md) | The state of the stage. |
**nextStageIds** | **string[]** | The element ids of the stages the case can enter directly after this stage. |

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
