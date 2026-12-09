# BatchOperationResponse

## Properties

Name | Type | Description | Notes
------------ | ------------- | ------------- | -------------
**batchOperationKey** | **string** | Key or (Operate Legacy ID &#x3D; UUID) of the batch operation. |
**state** | [**\Camunda\Orchestration\Api\Model\BatchOperationStateEnum**](BatchOperationStateEnum.md) |  |
**batchOperationType** | [**\Camunda\Orchestration\Api\Model\BatchOperationTypeEnum**](BatchOperationTypeEnum.md) | The type of the batch operation. This is &#x60;null&#x60; for batch operations whose type was never recorded in secondary storage, such as legacy Operate batch operations. |
**startDate** | **\DateTime** | The start date of the batch operation. This is &#x60;null&#x60; if the batch operation has not yet started. |
**endDate** | **\DateTime** | The end date of the batch operation. This is &#x60;null&#x60; while the batch operation is running or suspended. Once the &#x60;state&#x60; is &#x60;COMPLETED&#x60;, &#x60;PARTIALLY_COMPLETED&#x60; or &#x60;FAILED&#x60;, it is set only after all items have been processed (completed or failed). Until then it stays &#x60;null&#x60;, so a finished &#x60;state&#x60; does not guarantee an &#x60;endDate&#x60;. A canceled batch operation gets its end date when it is canceled. |
**actorType** | [**\Camunda\Orchestration\Api\Model\AuditLogActorTypeEnum**](AuditLogActorTypeEnum.md) | The type of the actor who performed the operation. This is &#x60;null&#x60; if the batch operation was created before 8.9, or if the actor information is not available. |
**actorId** | **string** | The ID of the actor who performed the operation. Available for batch operations created since 8.9. |
**operationsTotalCount** | **int** | The total number of items contained in this batch operation. |
**operationsFailedCount** | **int** | The number of items which failed during execution of the batch operation. (e.g. because they are rejected by the Zeebe engine). |
**operationsCompletedCount** | **int** | The number of successfully completed tasks. |
**errors** | [**\Camunda\Orchestration\Api\Model\BatchOperationError[]**](BatchOperationError.md) | The errors that occurred per partition during the batch operation. |

[[Back to Model list]](../../README.md#models) [[Back to API list]](../../README.md#endpoints) [[Back to README]](../../README.md)
