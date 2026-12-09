# VariableHistoryItemFilter

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**variableKey** | [**\Camunda\Orchestration\Api\Model\VariableKeyFilterProperty**](VariableKeyFilterProperty.md) | The key of the variable this history item belongs to. | [optional]
**processInstanceKey** | [**\Camunda\Orchestration\Api\Model\ProcessInstanceKeyFilterProperty**](ProcessInstanceKeyFilterProperty.md) | The key of the process instance of this variable. | [optional]
**name** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | Name of the variable. | [optional]
**scopeKey** | [**\Camunda\Orchestration\Api\Model\ScopeKeyFilterProperty**](ScopeKeyFilterProperty.md) | The key of the scope that defines where this variable is directly defined. This can be a process instance key (for process-level variables) or an element instance key (for local variables scoped to tasks, sub-processes, gateways, events, etc.). | [optional]
**elementId** | [**\Camunda\Orchestration\Api\Model\ElementIdFilterProperty**](ElementIdFilterProperty.md) | The model-defined id of the element that caused this change, if any. This can belong to a different process instance than the variable, for example the parent&#39;s call activity for &#x60;CALL_ACTIVITY_INPUT&#x60;. | [optional]
**elementInstanceKey** | [**\Camunda\Orchestration\Api\Model\ElementInstanceKeyFilterProperty**](ElementInstanceKeyFilterProperty.md) | The key of the element instance that caused this change, if any. This can belong to a different process instance than the variable, for example the parent&#39;s call activity for &#x60;CALL_ACTIVITY_INPUT&#x60;. | [optional]
**variableHistoryItemKey** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemKeyFilterProperty**](VariableHistoryItemKeyFilterProperty.md) | The unique key of this variable history item. | [optional]
**processDefinitionKey** | [**\Camunda\Orchestration\Api\Model\ProcessDefinitionKeyFilterProperty**](ProcessDefinitionKeyFilterProperty.md) | The key of the process definition. | [optional]
**processDefinitionId** | [**\Camunda\Orchestration\Api\Model\ProcessDefinitionIdFilterProperty**](ProcessDefinitionIdFilterProperty.md) | The id of the process definition. | [optional]
**tenantId** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | The tenant id of this variable. | [optional]
**timestamp** | [**\Camunda\Orchestration\Api\Model\DateTimeFilterProperty**](DateTimeFilterProperty.md) | The timestamp when this change occurred. | [optional]
**operationType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemOperationTypeFilterProperty**](VariableHistoryItemOperationTypeFilterProperty.md) | The type of operation that produced this variable change. | [optional]
**variableOperationType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemVariableOperationTypeFilterProperty**](VariableHistoryItemVariableOperationTypeFilterProperty.md) | What wrote this variable value. | [optional]
**actorType** | [**\Camunda\Orchestration\Api\Model\VariableHistoryItemActorTypeFilterProperty**](VariableHistoryItemActorTypeFilterProperty.md) | The type of the actor who performed the operation. | [optional]
**actorId** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | The id of the user or client that caused this change, if known. | [optional]
**agentElementId** | [**\Camunda\Orchestration\Api\Model\ElementIdFilterProperty**](ElementIdFilterProperty.md) | The element id of the agent that caused this change, for example the element id of an ad-hoc sub-process, if any. | [optional]

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
