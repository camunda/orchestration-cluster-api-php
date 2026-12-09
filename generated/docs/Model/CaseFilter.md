# CaseFilter

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**caseKey** | [**\Camunda\Orchestration\Api\Model\CaseKeyFilterProperty**](CaseKeyFilterProperty.md) | The unique key of the case. | [optional]
**processInstanceKey** | [**\Camunda\Orchestration\Api\Model\ProcessInstanceKeyFilterProperty**](ProcessInstanceKeyFilterProperty.md) | The key of the process instance the case runs in. | [optional]
**processDefinitionId** | [**\Camunda\Orchestration\Api\Model\ProcessDefinitionIdFilterProperty**](ProcessDefinitionIdFilterProperty.md) | The BPMN process id of the process definition the case belongs to. | [optional]
**tenantId** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | The tenant ID of the case. | [optional]
**businessId** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | The business id of the case. | [optional]
**title** | [**\Camunda\Orchestration\Api\Model\StringFilterProperty**](StringFilterProperty.md) | The title of the case. | [optional]
**state** | [**\Camunda\Orchestration\Api\Model\CaseStateFilterProperty**](CaseStateFilterProperty.md) | The state of the case. | [optional]
**stages** | [**\Camunda\Orchestration\Api\Model\CaseStageFilter[]**](CaseStageFilter.md) | Filters cases by their stages. A case matches an entry when at least one of its stages matches all properties of that entry. The case must match all entries. | [optional]

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
