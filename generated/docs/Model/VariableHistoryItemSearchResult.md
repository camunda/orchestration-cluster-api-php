# VariableHistoryItemSearchResult

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**variableHistoryItemKey** | **string** | The unique key of this variable history item. |
**variableKey** | **string** | The key of the variable this history item belongs to. |
**name** | **string** | Name of the variable. |
**scopeKey** | [**\Camunda\Orchestration\Api\Model\ScopeKey**](ScopeKey.md) | The key of the scope where this variable is directly defined. For process-level variables, this is the process instance key. For local variables, this is the key of the specific element instance where the variable is directly defined. |
**elementInstanceKey** | **string** | The key of the element instance that caused this change, if any. This can belong to a different process instance than the variable, for example the parent&#39;s call activity for &#x60;CALL_ACTIVITY_INPUT&#x60;. |
**elementId** | **string** | The model-defined id of the element that caused this change, if any. This can belong to a different process instance than the variable, for example the parent&#39;s call activity for &#x60;CALL_ACTIVITY_INPUT&#x60;. |
**processInstanceKey** | **string** | The key of the process instance of this variable. |
**rootProcessInstanceKey** | **string** | The key of the root process instance. The root process instance is the top-level ancestor in the process instance hierarchy. This field is only present for data belonging to process instance hierarchies created in version 8.9 or later. |
**processDefinitionKey** | **string** | The key of the process definition. |
**processDefinitionId** | **string** | The id of the process definition. |
**tenantId** | **string** | The tenant id of this variable. |
**timestamp** | **\DateTime** | The timestamp when this change occurred. |
**operationType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemOperationTypeEnum**](VariableHistoryItemOperationTypeEnum.md) |  |
**variableOperationType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemVariableOperationTypeEnum**](VariableHistoryItemVariableOperationTypeEnum.md) |  |
**actorType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemActorTypeEnum**](VariableHistoryItemActorTypeEnum.md) |  |
**actorId** | **string** | The id of the user or client that caused this change, if known. |
**agentElementId** | **string** | The element id of the agent that caused this change, for example the element id of an ad-hoc sub-process, if any. |
**value** | **string** | Value of this variable change. Can be truncated, also when &#x60;truncateValues&#x60; is false, for the output collection of a multi-instance element or an ad-hoc sub-process. |
**isTruncated** | **bool** | Indicates if the value is truncated. |

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
