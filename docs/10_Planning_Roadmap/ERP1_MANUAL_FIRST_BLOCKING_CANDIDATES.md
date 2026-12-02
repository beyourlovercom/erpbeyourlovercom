# ERP1 Manual First — M1 后端拦截候选登记

扫描范围：Orders、Logistics、Inventory、Sync；开发分支 b76b7599 加本轮工作树。匹配 abort_if、abort_unless、HttpException(409)。这是候选文件级清单，不是已分类的不合理拦截数量。尚需逐条审计其他 throw、validation、队列过滤和前端禁用；禁止批量移除独立门禁。

本次匹配 695 行，99 个文件。

| 候选文件 | 匹配行 |
|---|---:|
| `app/Modules/Inventory/Application/FactoryNativeImportService.php` | 10 |
| `app/Modules/Inventory/Application/InventoryBatchSyncService.php` | 2 |
| `app/Modules/Inventory/Application/InventoryService.php` | 5 |
| `app/Modules/Inventory/Application/PackagingOptimizationWorkspace.php` | 1 |
| `app/Modules/Inventory/Application/Sync/XlsxAdapter.php` | 6 |
| `app/Modules/Inventory/Application/WarehouseClearanceService.php` | 1 |
| `app/Modules/Inventory/Experience/Controllers/InventoryController.php` | 6 |
| `app/Modules/Inventory/Experience/Controllers/MorePlusInventorySyncController.php` | 4 |
| `app/Modules/Inventory/Experience/Controllers/PackagingMeasurementController.php` | 24 |
| `app/Modules/Inventory/Experience/Controllers/WarehouseController.php` | 12 |
| `app/Modules/Logistics/Application/AllocationCostReviewHold.php` | 1 |
| `app/Modules/Logistics/Application/AllocationCostReviewSettings.php` | 6 |
| `app/Modules/Logistics/Application/AllocationDispatchFence.php` | 4 |
| `app/Modules/Logistics/Application/AllocationFreezeLifecycle.php` | 2 |
| `app/Modules/Logistics/Application/AssistedFulfillmentService.php` | 2 |
| `app/Modules/Logistics/Application/AutomaticAllocationService.php` | 2 |
| `app/Modules/Logistics/Application/Domestic/DomesticReviewDecisionService.php` | 14 |
| `app/Modules/Logistics/Application/Domestic/DomesticTrackingReturnService.php` | 3 |
| `app/Modules/Logistics/Application/FulfillmentAllocationSubmissionService.php` | 47 |
| `app/Modules/Logistics/Application/FulfillmentDerivedOrderService.php` | 17 |
| `app/Modules/Logistics/Application/FulfillmentPaymentGate.php` | 1 |
| `app/Modules/Logistics/Application/GiftSkuResolutionService.php` | 6 |
| `app/Modules/Logistics/Application/ManualBusinessRisk.php` | 2 |
| `app/Modules/Logistics/Application/OverseaFiles/CanadaOutboundExporter.php` | 5 |
| `app/Modules/Logistics/Application/OverseaFiles/MorePlusOutboundExporter.php` | 5 |
| `app/Modules/Logistics/Application/OverseaFiles/OverseaOutboundFileService.php` | 7 |
| `app/Modules/Logistics/Application/OverseaFiles/Wms64OutboundExporter.php` | 10 |
| `app/Modules/Logistics/Application/OverseaManualShipmentService.php` | 17 |
| `app/Modules/Logistics/Application/OverseaTrackingReturnService.php` | 5 |
| `app/Modules/Logistics/Application/OverseaWarehouseReviewService.php` | 33 |
| `app/Modules/Logistics/Application/ParentFulfillmentReallocationService.php` | 5 |
| `app/Modules/Logistics/Application/PendingAllocationEntryPolicy.php` | 1 |
| `app/Modules/Logistics/Application/PendingFulfillmentReallocationService.php` | 48 |
| `app/Modules/Logistics/Application/ReplacementFulfillmentService.php` | 11 |
| `app/Modules/Logistics/Application/ShipOut/ShipOutProductionCanaryPreflight.php` | 1 |
| `app/Modules/Logistics/Application/ShipOut/ShipOutRetryPreparation.php` | 9 |
| `app/Modules/Logistics/Application/ShipOut/ShipOutSandboxDispatchService.php` | 1 |
| `app/Modules/Logistics/Application/ShipOut/ShipOutTrackingApplyService.php` | 2 |
| `app/Modules/Logistics/Application/ShipmentCompletionSemantics.php` | 1 |
| `app/Modules/Logistics/Application/ShipmentService.php` | 42 |
| `app/Modules/Logistics/Application/WarehouseBatchReturnAllocationService.php` | 7 |
| `app/Modules/Logistics/Application/WarehouseExceptionResolution.php` | 20 |
| `app/Modules/Logistics/Application/WarehouseFinalSkuResolver.php` | 4 |
| `app/Modules/Logistics/Application/WarehousePhysicalSkuResolver.php` | 8 |
| `app/Modules/Logistics/Application/WebsiteSyncException.php` | 3 |
| `app/Modules/Logistics/Application/Xlwms/ReshipmentApprovalService.php` | 1 |
| `app/Modules/Logistics/Application/Xlwms/ReshipmentDispatchService.php` | 2 |
| `app/Modules/Logistics/Application/Xlwms/ReshipmentIntentService.php` | 1 |
| `app/Modules/Logistics/Application/Xlwms/SingleOrderDispatch.php` | 4 |
| `app/Modules/Logistics/Application/Xlwms/UsNyTrackingStage.php` | 1 |
| `app/Modules/Logistics/Application/Xlwms/XlwmsWebDraftService.php` | 3 |
| `app/Modules/Logistics/Experience/Controllers/AllocationCostReviewController.php` | 1 |
| `app/Modules/Logistics/Experience/Controllers/CanadaOutboundBatchController.php` | 5 |
| `app/Modules/Logistics/Experience/Controllers/CarrierController.php` | 4 |
| `app/Modules/Logistics/Experience/Controllers/ChinaSmallPacketBarcode69Controller.php` | 2 |
| `app/Modules/Logistics/Experience/Controllers/DeTianyunOutboundBatchController.php` | 4 |
| `app/Modules/Logistics/Experience/Controllers/DomesticInlineTrackingController.php` | 6 |
| `app/Modules/Logistics/Experience/Controllers/DomesticLogisticsController.php` | 17 |
| `app/Modules/Logistics/Experience/Controllers/LogisticsController.php` | 8 |
| `app/Modules/Logistics/Experience/Controllers/LogisticsRateCenterController.php` | 3 |
| `app/Modules/Logistics/Experience/Controllers/LogisticsTrackingPushController.php` | 7 |
| `app/Modules/Logistics/Experience/Controllers/OverseaBulkShipmentController.php` | 2 |
| `app/Modules/Logistics/Experience/Controllers/OverseaWarehouseController.php` | 26 |
| `app/Modules/Logistics/Experience/Controllers/ShipOutMorePlusController.php` | 6 |
| `app/Modules/Logistics/Experience/Controllers/ShipOutMorePlusManualFulfillmentController.php` | 1 |
| `app/Modules/Logistics/Experience/Controllers/ShipOutProductionBatchController.php` | 2 |
| `app/Modules/Logistics/Experience/Controllers/ShipOutProductionV1Controller.php` | 11 |
| `app/Modules/Logistics/Experience/Controllers/TingonFulfillmentController.php` | 4 |
| `app/Modules/Logistics/Experience/Controllers/UsNyOutboundBatchController.php` | 4 |
| `app/Modules/Logistics/Experience/Controllers/WarehouseBatchReturnAllocationController.php` | 2 |
| `app/Modules/Logistics/Experience/Controllers/XlwmsReshipmentController.php` | 3 |
| `app/Modules/Logistics/Experience/Controllers/XlwmsSingleOrderController.php` | 1 |
| `app/Modules/Logistics/Experience/Middleware/RequireFulfillmentAllocation.php` | 1 |
| `app/Modules/Logistics/Experience/Middleware/RequireLogisticsExecution.php` | 1 |
| `app/Modules/Logistics/Experience/Middleware/RequireLogisticsReview.php` | 1 |
| `app/Modules/Logistics/Experience/Middleware/RequireShipOutProductionV1Operator.php` | 1 |
| `app/Modules/Orders/Application/KolOrderAccessScope.php` | 3 |
| `app/Modules/Orders/Application/ManualOrderItemAmendment.php` | 1 |
| `app/Modules/Orders/Application/OrderAuxiliaryStatusService.php` | 4 |
| `app/Modules/Orders/Application/OrderCoreStatusTransitionService.php` | 21 |
| `app/Modules/Orders/Application/OrderProgressTransitionService.php` | 9 |
| `app/Modules/Orders/Application/OrderService.php` | 1 |
| `app/Modules/Orders/Application/OrderWarehouseRouting.php` | 24 |
| `app/Modules/Orders/Application/OrderWorkflowStatusService.php` | 3 |
| `app/Modules/Orders/Experience/Controllers/KolLogisticsController.php` | 1 |
| `app/Modules/Orders/Experience/Controllers/KolOrderLinkPreviewController.php` | 1 |
| `app/Modules/Orders/Experience/Controllers/OrderAddressController.php` | 5 |
| `app/Modules/Orders/Experience/Controllers/OrderCollaborationPartnerController.php` | 3 |
| `app/Modules/Orders/Experience/Controllers/OrderContactController.php` | 3 |
| `app/Modules/Orders/Experience/Controllers/OrderController.php` | 31 |
| `app/Modules/Orders/Experience/Controllers/OrderMasterController.php` | 1 |
| `app/Modules/Orders/Experience/Controllers/OrderNoteController.php` | 2 |
| `app/Modules/Orders/Experience/Controllers/OrderOmsTransferController.php` | 1 |
| `app/Modules/Orders/Experience/Controllers/OrderOperationalArchiveController.php` | 9 |
| `app/Modules/Orders/Experience/Controllers/OrderSavedViewController.php` | 2 |
| `app/Modules/Orders/Experience/Controllers/OrderTrashController.php` | 4 |
| `app/Modules/Orders/Experience/Controllers/OrderWarehouseRouteController.php` | 1 |
| `app/Modules/Orders/Experience/Controllers/WooCommerceInboundController.php` | 2 |
| `app/Modules/Sync/Experience/Controllers/DeTianyunWarehouseSyncController.php` | 5 |

## 已完成分类与改造
- ShipmentService / DomesticInlineTrackingController：缺货标记对暂存及确认真实出库属于普通业务风险；同一风险通过 ManualBusinessRisk 显式确认；本地登记与外部推单分开。
- Domestic Index / Grid：允许缺货队列员工打开真实物流登记；不移除审核、真实单号、渠道与权限校验。
- 待分类：官网同步 remote conflict/恢复权限、各仓重推接口契约、国内批量导出/回传、海外确认发货的其他历史状态、根单改仓等。

## 第三批场景分类与验证（未发布）
| 入口 | 分类及处理 | 验证边界 |
|---|---|---|
| LogisticsTrackingPushController / 国内海外列表 | 普通历史同步失败/冲突：统一确认后原服务恢复 | 真实官网冲突仍保留；不伪报成功；批量不变 |
| WarehouseExceptionResolution / 异常表 | 历史异常、疑似重复：统一确认后核对/人工接管；确定未建单才恢复待推送 | 不授权未知结果直接 CREATE；保留原单和真实拒绝 |
| FulfillmentAllocationSubmissionService / 原单改仓 | 未建单根单：确认后标准分仓，保留订单和履约身份 | 费用审核独立，审批时重新核验；驳回保留原仓；已建单契约仍待验证 |
本轮回归 276/5379 后端、240 前端、类型检查与构建通过。695 行/99 文件仍是原候选扫描基线，不能当作全量分类完成。

## 第五批分类（未发布）
- 国内/海外回传：缺货历史为普通风险，共用 ManualBusinessRisk/TrackingReturnRisk；仅在真实出库及已确认文件行范围内允许登记，实际仓库审核等独立约束不放宽。
- 混合选中导出：不将某订单 SKU 缺失升级为整批 veto；缺失 SKU 本身仍是模板真实必需字段。
- 已建单重推/取消跨仓：本地历史与真实外部证据需分别核对。目前未有全仓已取消后同号接单合同证据；不能将已有只读核验或预检恢复当作真实创建契约。M1 全量逐条审计仍未完成。

## 第六批分类（未发布）
- DomesticDispatchEligibility / DomesticPendingBatchExporter：缺货本身是普通风险，已选国内缺货订单的通用 Excel 可经现有 ManualBusinessRisk 确认导出；状态不变。保留实际仓、待发货状态、无效 SKU/汇率、外采未放行、独立费用审核及人工冻结。常规下载和承运商专用表不改变。其他入口仍待分类。
- PendingFulfillmentReallocationService：已完成的 MorePlus 唯一 A 转美东专项具备签名取消未出库验证；当前其余限制需按真实证据和原单结构逐项核验，不是已完成全仓取消改仓。
- 本轮 225/5256 后端、149 前端、类型及构建通过。全局候选清单尚未逐条分类完毕。
