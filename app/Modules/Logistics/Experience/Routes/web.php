<?php

use App\Modules\Logistics\Application\AllocationCostReviewSettings;
use App\Modules\Logistics\Application\FulfillmentAllocationSubmissionService;
use App\Modules\Logistics\Application\PendingFulfillmentReallocationService;
use App\Modules\Logistics\Application\ShipOut\ShipOutFailureReason;
use App\Modules\Logistics\Application\WarehouseExceptionResolution;
use App\Modules\Logistics\Experience\Controllers\AllocationCostReviewController;
use App\Modules\Logistics\Experience\Controllers\CanadaOutboundBatchController;
use App\Modules\Logistics\Experience\Controllers\CarrierController;
use App\Modules\Logistics\Experience\Controllers\CountryCarrierRuleController;
use App\Modules\Logistics\Experience\Controllers\RegionalRoutingRuleController;
use App\Modules\Logistics\Experience\Controllers\ChinaSmallPacketBarcode69Controller;
use App\Modules\Logistics\Experience\Controllers\DeTianyunOutboundBatchController;
use App\Modules\Logistics\Experience\Controllers\DomesticInlineTrackingController;
use App\Modules\Logistics\Experience\Controllers\DomesticLogisticsController;
use App\Modules\Logistics\Experience\Controllers\HistoricalImportController;
use App\Modules\Logistics\Experience\Controllers\LegacyShipmentArchiveController;
use App\Modules\Logistics\Experience\Controllers\LogisticsController;
use App\Modules\Logistics\Experience\Controllers\LogisticsRateCenterController;
use App\Modules\Logistics\Experience\Controllers\LogisticsTrackingPushController;
use App\Modules\Logistics\Experience\Controllers\OverseaWarehouseController;
use App\Modules\Logistics\Experience\Controllers\ShipOutMorePlusController;
use App\Modules\Logistics\Experience\Controllers\ShipOutProductionBatchController;
use App\Modules\Logistics\Experience\Controllers\ShipOutProductionV1Controller;
use App\Modules\Logistics\Experience\Controllers\SpeedaPendingController;
use App\Modules\Logistics\Experience\Controllers\TingonFulfillmentController;
use App\Modules\Logistics\Experience\Controllers\UsNyOutboundBatchController;
use App\Modules\Logistics\Experience\Controllers\WarehouseBatchReturnAllocationController;
use App\Modules\Logistics\Experience\Controllers\XlwmsReshipmentController;
use App\Modules\Logistics\Experience\Controllers\XlwmsSingleOrderController;
use App\Modules\Logistics\Experience\Controllers\XlwmsWarehouseBatchController;
use App\Modules\Logistics\Experience\Middleware\RejectXlwmsAutomaticCreate;
use App\Modules\Logistics\Experience\Middleware\RequireFulfillmentAllocation;
use App\Modules\Logistics\Experience\Middleware\RequireLogisticsExecution;
use App\Modules\Logistics\Experience\Middleware\RequireLogisticsReview;
use App\Modules\Logistics\Experience\Middleware\RequireShipOutProductionV1Operator;
use App\Modules\Orders\Infrastructure\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

Route::middleware(['web', 'auth'])->group(function (): void {
    $execution = ['can:logistics.operate', RequireLogisticsExecution::class];
    $review = [RequireLogisticsReview::class];
    $allocation = [RequireFulfillmentAllocation::class];
    Route::get('/logistics', fn () => redirect()->route('logistics.wait-stock'))->middleware('can:logistics.view')->name('shell.logistics');
    Route::get('/logistics/pending', fn () => redirect()->route('logistics.wait-stock'))->middleware('can:logistics.view')->name('logistics.pending');
    Route::post('/logistics/allocation-cost-review/batches', [\App\Modules\Logistics\Experience\Controllers\AllocationReviewBatchController::class, 'store']);
    Route::get('/logistics/allocation-cost-review/batches/latest', [\App\Modules\Logistics\Experience\Controllers\AllocationReviewBatchController::class, 'latest']);
    Route::get('/logistics/allocation-cost-review/batches/{id}', [\App\Modules\Logistics\Experience\Controllers\AllocationReviewBatchController::class, 'show'])->whereUuid('id');
    Route::get('/logistics/allocation-cost-review', [AllocationCostReviewController::class, 'index'])->name('logistics.allocation-cost-review');
    Route::get('/logistics/allocation-cost-review/{order}/rate-preview', [AllocationCostReviewController::class, 'ratePreview'])->whereNumber('order')->name('logistics.allocation-cost-review.rate-preview');
    Route::get('/logistics/allocation-cost-review/{order}/context', [AllocationCostReviewController::class, 'context'])->whereNumber('order')->name('logistics.allocation-cost-review.context');
    Route::get('/logistics/allocation-cost-review/{order}/alternatives', [AllocationCostReviewController::class, 'alternatives'])->whereNumber('order')->name('logistics.allocation-cost-review.alternatives');
    Route::post('/logistics/allocation-cost-review/{order}/decide', [AllocationCostReviewController::class, 'decide'])->whereNumber('order')->name('logistics.allocation-cost-review.decide');
    Route::patch('/logistics/allocation-cost-review/settings', [AllocationCostReviewController::class, 'update'])->name('logistics.allocation-cost-review.settings');
    Route::get('/logistics/wait-stock', [LogisticsController::class, 'waitStock'])->middleware('can:logistics.view')->name('logistics.wait-stock');
    Route::get('/logistics/china/orders/{order}/barcode-69', ChinaSmallPacketBarcode69Controller::class)->middleware('can:logistics.view')->whereNumber('order')->name('logistics.china.barcode-69');
    Route::get('/logistics/tingon', [TingonFulfillmentController::class, 'index'])->middleware('can:logistics.view')->name('logistics.tingon');
    Route::post('/logistics/tingon/orders/{order}/save', [TingonFulfillmentController::class, 'save'])->middleware($execution)->whereNumber('order')->name('logistics.tingon.save');
    Route::post('/logistics/tingon/orders/{order}/ship', [TingonFulfillmentController::class, 'ship'])->middleware($execution)->whereNumber('order')->name('logistics.tingon.ship');
    Route::post('/logistics/tingon/orders/{order}/tracking', [TingonFulfillmentController::class, 'tracking'])->middleware($execution)->whereNumber('order')->name('logistics.tingon.tracking');
    Route::get('/logistics/china', [DomesticLogisticsController::class, 'index'])->name('logistics.china');
    Route::post('/logistics/china/orders/{order}/carrier-service', [DomesticInlineTrackingController::class, 'selectCarrierService'])
        ->middleware($execution)->whereNumber('order')->name('logistics.china.carrier-service');
    Route::post('/logistics/china/orders/{order}/tracking-draft', [DomesticInlineTrackingController::class, 'save'])
        ->middleware($execution)->whereNumber('order')->name('logistics.china.tracking-draft');
    Route::post('/logistics/china/orders/{order}/quick-ship', [DomesticInlineTrackingController::class, 'ship'])
        ->middleware($execution)->whereNumber('order')->name('logistics.china.quick-ship');
    Route::post('/logistics/tracking-outbound/selected', [LogisticsTrackingPushController::class, 'selected'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.tracking-outbound.selected:'])->name('logistics.tracking-outbound.selected');
    Route::post('/logistics/china/speeda/pending', [SpeedaPendingController::class, 'submit'])
        ->middleware($execution)->name('logistics.china.speeda.pending');
    Route::post('/logistics/china/speeda/readback', [SpeedaPendingController::class, 'readback'])
        ->middleware([...$execution, 'throttle:10,1,erp-logistics:logistics.china.speeda.readback:'])->name('logistics.china.speeda.readback');
    Route::post('/logistics/china/orders/{order}/speeda-readback-apply', [SpeedaPendingController::class, 'applyReadback'])
        ->middleware([...$execution, 'throttle:10,1,erp-logistics:logistics.china.speeda.apply:'])->whereNumber('order')->name('logistics.china.speeda.readback.apply');
    Route::get('/logistics/china/orders/{order}/speeda-label', [SpeedaPendingController::class, 'label'])
        ->middleware($execution)->whereNumber('order')->name('logistics.china.speeda.label');
    Route::get('/logistics/china/today/export', [DomesticLogisticsController::class, 'exportTodayOrders'])->middleware('can:logistics.view')->name('logistics.china.today.export');
    Route::get('/logistics/china/export/{provider}', [DomesticLogisticsController::class, 'export'])->middleware('can:logistics.view')->whereIn('provider', ['4px', 'weship'])->name('logistics.china.export');
    Route::get('/logistics/china/pending-batch/export', [DomesticLogisticsController::class, 'exportPendingBatch'])->middleware('can:logistics.view')->name('logistics.china.pending-batch.export');
    Route::get('/logistics/china/pending-batch/export-sku-merged', [DomesticLogisticsController::class, 'exportPendingBatchSkuMerged'])->middleware('can:logistics.view')->name('logistics.china.pending-batch.export-sku-merged');
    Route::post('/logistics/china/stockout/export-selected', [DomesticLogisticsController::class, 'exportStockoutSelected'])->middleware($execution)->name('logistics.china.stockout.export-selected');
    Route::post('/logistics/china/tracking-import/preview', [DomesticLogisticsController::class, 'previewUnifiedTrackingReturn'])->middleware($execution)->name('logistics.china.tracking-import.unified-preview');
    Route::post('/logistics/china/pending-batch/tracking-import/preview', [DomesticLogisticsController::class, 'previewPendingBatch'])->middleware($execution)->name('logistics.china.pending-batch.tracking-import.preview');
    Route::post('/logistics/china/pending-batch/tracking-import/apply', [DomesticLogisticsController::class, 'applyPendingBatch'])->middleware($execution)->name('logistics.china.pending-batch.tracking-import.apply');
    Route::post('/logistics/china/{provider}/tracking-import/preview', [DomesticLogisticsController::class, 'previewTrackingReturn'])->middleware($execution)->whereIn('provider', ['4px', 'weship'])->name('logistics.china.tracking-import.preview');
    Route::post('/logistics/china/{provider}/tracking-import/apply', [DomesticLogisticsController::class, 'applyTrackingReturn'])->middleware($execution)->whereIn('provider', ['4px', 'weship'])->name('logistics.china.tracking-import.apply');
    Route::post('/logistics/china/batch-review', [DomesticLogisticsController::class, 'batchReview'])
        ->middleware(['can:domestic.review', 'throttle:100,1,erp-logistics:logistics.china.batch-review:'])->name('logistics.china.batch-review');
    Route::post('/logistics/china/batch-return-allocation', [WarehouseBatchReturnAllocationController::class, 'domestic'])
        ->middleware(['can:domestic.review', 'throttle:100,1,erp-logistics:logistics.china.batch-return-allocation:'])->name('logistics.china.batch-return-allocation');
    Route::post('/logistics/china/orders/{order}/approve', [DomesticLogisticsController::class, 'approve'])->middleware('can:domestic.review')->name('logistics.china.approve');
    Route::post('/logistics/china/orders/{order}/stockout', [DomesticLogisticsController::class, 'stockout'])->middleware('can:domestic.review')->name('logistics.china.stockout');
    Route::post('/logistics/china/orders/{order}/return-allocation', [DomesticLogisticsController::class, 'returnAllocation'])->middleware('can:domestic.review')->name('logistics.china.return-allocation');
    Route::post('/logistics/china/orders/{order}/restock', [DomesticLogisticsController::class, 'restock'])->middleware('can:domestic.review')->name('logistics.china.restock');
    Route::post('/logistics/china/orders/{order}/reject', [DomesticLogisticsController::class, 'reject'])->middleware('can:domestic.review')->name('logistics.china.reject');
    Route::post('/logistics/china/orders/{order}/reopen-review', [DomesticLogisticsController::class, 'reopenReview'])->middleware('can:domestic.review')->name('logistics.china.reopen-review');
    Route::post('/logistics/oversea/batch-review', [OverseaWarehouseController::class, 'batchReview'])
        ->middleware([...$review, 'throttle:100,1,erp-logistics:logistics.oversea.batch-review:'])->name('logistics.oversea.batch-review');
    Route::post('/logistics/oversea/batch-return-allocation', [WarehouseBatchReturnAllocationController::class, 'oversea'])
        ->middleware([...$review, 'throttle:100,1,erp-logistics:logistics.oversea.batch-return-allocation:'])->name('logistics.oversea.batch-return-allocation');
    Route::post('/logistics/oversea/orders/{order}/stockout', [OverseaWarehouseController::class, 'stockout'])
        ->middleware($review)->whereNumber('order')->name('logistics.oversea.stockout');
    Route::post('/logistics/oversea/orders/{order}/restock', [OverseaWarehouseController::class, 'restock'])
        ->middleware($review)->whereNumber('order')->name('logistics.oversea.restock');
    Route::get('/logistics/oversea/{warehouse?}', [OverseaWarehouseController::class, 'index'])->middleware('can:logistics.view')->where('warehouse', 'us-ny|us-moreplus|us-3sm|us-sm|us-sj|usa-sj|de-tianyun|ca|us-amz')->name('logistics.oversea');
    Route::get('/logistics/oversea/us-3sm/orders/{order}/manual-export',
        [OverseaWarehouseController::class, 'exportManualUsSmOrder'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.manual.export:'])
        ->whereNumber('order')->name('logistics.xlwms.manual.export');
    Route::post('/logistics/oversea/us-3sm/xlwms/sync', [XlwmsWarehouseBatchController::class, 'sync'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, RejectXlwmsAutomaticCreate::class, 'throttle:100,1,erp-logistics:logistics.xlwms.warehouse.sync:'])
        ->name('logistics.xlwms.warehouse.sync');
    Route::post('/logistics/oversea/us-3sm/xlwms/refresh-statuses', [XlwmsWarehouseBatchController::class, 'refresh'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.warehouse.refresh-statuses:'])
        ->name('logistics.xlwms.warehouse.refresh-statuses');
    Route::get('/logistics/oversea/us-3sm/orders/{order}/xlwms/preflight',
        [XlwmsSingleOrderController::class, 'inlinePreflight'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.xlwms.order.inline-preflight:'])
        ->whereNumber('order')->name('logistics.xlwms.order.inline-preflight');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/send',
        [XlwmsSingleOrderController::class, 'send'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, RejectXlwmsAutomaticCreate::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.send:'])
        ->whereNumber('order')->name('logistics.xlwms.order.send');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/web-draft',
        [XlwmsSingleOrderController::class, 'webDraft'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, RejectXlwmsAutomaticCreate::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.web-draft:'])
        ->whereNumber('order')->name('logistics.xlwms.order.web-draft');
    Route::get('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-preflight',
        [XlwmsReshipmentController::class, 'preflight'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-preflight:'])
        ->whereNumber('order')->name('logistics.xlwms.order.reship-preflight');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-intent',
        [XlwmsReshipmentController::class, 'requestIntent'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-intent:'])
        ->whereNumber('order')->name('logistics.xlwms.order.reship-intent');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-approve',
        [XlwmsReshipmentController::class, 'approveIntent'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-approve:'])
        ->whereNumber('order')->name('logistics.xlwms.order.reship-approve');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-manual-bind/{requestId}',
        [XlwmsReshipmentController::class, 'bindManualDraft'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-manual-bind:'])
        ->whereNumber('order')->whereUuid('requestId')->name('logistics.xlwms.order.reship-manual-bind');
    Route::get('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-manual-draft/{requestId}',
        [XlwmsReshipmentController::class, 'manualDraftExport'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-manual-draft:'])
        ->whereNumber('order')->whereUuid('requestId')->name('logistics.xlwms.order.reship-manual-draft');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-create',
        [XlwmsReshipmentController::class, 'createDraft'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, RejectXlwmsAutomaticCreate::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-create:'])
        ->whereNumber('order')->name('logistics.xlwms.order.reship-create');
    Route::get('/logistics/oversea/us-3sm/orders/{order}/xlwms/reship-status/{requestId}',
        [XlwmsReshipmentController::class, 'status'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reship-status:'])
        ->whereNumber('order')->whereUuid('requestId')->name('logistics.xlwms.order.reship-status');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/status',
        [XlwmsSingleOrderController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.xlwms.order.status:'])
        ->whereNumber('order')->name('logistics.xlwms.order.status');
    Route::post('/logistics/oversea/us-3sm/orders/{order}/xlwms/reconcile',
        [XlwmsSingleOrderController::class, 'reconcile'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.order.reconcile:'])
        ->whereNumber('order')->name('logistics.xlwms.order.reconcile');
    // DE/Hannover reuses the MorePlus selected-order preview/queue UX.
    // These isolated-Dev endpoints do not contain any OMS CREATE path.
    Route::get('/logistics/oversea/us-ny/xlwms/batch/preview', [UsNyOutboundBatchController::class, 'preview'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:ny.batch.preview:'])->name('logistics.ny.batch.preview');
    Route::post('/logistics/oversea/us-ny/xlwms/batch/start', [UsNyOutboundBatchController::class, 'start'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:ny.batch.start:'])->name('logistics.ny.batch.start');
    Route::get('/logistics/oversea/us-ny/xlwms/batch/{batchId}/status', [UsNyOutboundBatchController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:ny.batch.status:'])->whereUuid('batchId')->name('logistics.ny.batch.status');
    Route::get('/logistics/oversea/de-tianyun/xlwms/batch/preview',
        [DeTianyunOutboundBatchController::class, 'preview'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.xlwms.de.batch.preview:'])->name('logistics.xlwms.de.batch.preview');
    Route::post('/logistics/oversea/de-tianyun/xlwms/batch/start',
        [DeTianyunOutboundBatchController::class, 'start'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.xlwms.de.batch.start:'])
        ->name('logistics.xlwms.de.batch.start');
    Route::get('/logistics/oversea/de-tianyun/xlwms/batch/{batchId}/status',
        [DeTianyunOutboundBatchController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.xlwms.de.batch.status:'])
        ->whereUuid('batchId')->name('logistics.xlwms.de.batch.status');
    // MorePlus / ShipOut: sandbox-only preview/dispatch/readback, strictly
    // scoped to the existing US-LA overseas workbench and ERP order identity.
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/label-stage',
        [ShipOutMorePlusController::class, 'stageLabel'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.shipout.label-stage:'])
        ->whereNumber('order')->name('logistics.shipout.label-stage');
    // Mode 6 label tokens only travel in POST bodies, never GET URLs/logs.
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/preflight',
        [ShipOutMorePlusController::class, 'preflight'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.shipout.preflight.label:'])
        ->whereNumber('order')->name('logistics.shipout.preflight.label');
    Route::get('/logistics/oversea/us-moreplus/orders/{order}/shipout/preflight',
        [ShipOutMorePlusController::class, 'preflight'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.preflight:'])
        ->whereNumber('order')->name('logistics.shipout.preflight');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/send',
        [ShipOutMorePlusController::class, 'send'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.shipout.send:'])
        ->whereNumber('order')->name('logistics.shipout.send');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/status',
        [ShipOutMorePlusController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.status:'])
        ->whereNumber('order')->name('logistics.shipout.status');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/apply',
        [ShipOutMorePlusController::class, 'apply'])
        ->middleware(['can:logistics.operate', RequireLogisticsExecution::class, 'throttle:100,1,erp-logistics:logistics.shipout.apply:'])
        ->whereNumber('order')->name('logistics.shipout.apply');
    // Production V1 uses existing, signed R10 transport and one-shot ledger.
    // Independent default-OFF flags; no sandbox endpoint or bulk/automatic retries.
    Route::get('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/preflight',
        [ShipOutProductionV1Controller::class, 'preflight'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.production.preflight:'])
        ->whereNumber('order')->name('logistics.shipout.production.preflight');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/send',
        [ShipOutProductionV1Controller::class, 'send'])
        ->middleware(['can:logistics.view', RequireShipOutProductionV1Operator::class, 'throttle:100,1,erp-logistics:logistics.shipout.production.send:'])
        ->whereNumber('order')->name('logistics.shipout.production.send');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/status',
        [ShipOutProductionV1Controller::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.production.status:'])
        ->whereNumber('order')->name('logistics.shipout.production.status');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/retry-prepare',
        [ShipOutProductionV1Controller::class, 'prepareCancelledRetry'])
        ->middleware(['can:logistics.view', RequireShipOutProductionV1Operator::class, 'throttle:100,1,erp-logistics:logistics.shipout.production.retry-prepare:'])
        ->whereNumber('order')->name('logistics.shipout.production.retry-prepare');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/retry-reference',
        [ShipOutProductionV1Controller::class, 'prepareRetryReference'])
        ->middleware(['can:logistics.view', RequireShipOutProductionV1Operator::class, 'throttle:100,1,erp-logistics:logistics.shipout.production.retry-reference:'])
        ->whereNumber('order')->name('logistics.shipout.production.retry-reference');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/retry-preview',
        [ShipOutProductionV1Controller::class, 'retryPreview'])
        ->middleware(['can:logistics.view', RequireShipOutProductionV1Operator::class, 'throttle:100,1,erp-logistics:logistics.shipout.production.retry-preview:'])
        ->whereNumber('order')->name('logistics.shipout.production.retry-preview');
    Route::post('/logistics/oversea/us-moreplus/orders/{order}/shipout/production/retry-send',
        [ShipOutProductionV1Controller::class, 'retrySend'])
        ->middleware(['can:logistics.view', RequireShipOutProductionV1Operator::class, 'throttle:100,1,erp-logistics:logistics.shipout.production.retry-send:'])
        ->whereNumber('order')->name('logistics.shipout.production.retry-send');
    Route::get('/logistics/oversea/us-moreplus/shipout/batch/preview',
        [ShipOutProductionBatchController::class, 'preview'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.production.batch.preview:'])
        ->name('logistics.shipout.production.batch.preview');
    Route::post('/logistics/oversea/us-moreplus/shipout/batch/start',
        [ShipOutProductionBatchController::class, 'start'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.production.batch.start:'])
        ->name('logistics.shipout.production.batch.start');
    Route::get('/logistics/oversea/us-moreplus/shipout/batch/{batchId}/status',
        [ShipOutProductionBatchController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.shipout.production.batch.status:'])
        ->whereUuid('batchId')->name('logistics.shipout.production.batch.status');
    Route::get('/logistics/oversea/ca/wlwy/batch/preview', [CanadaOutboundBatchController::class, 'preview'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:ca.batch.preview:'])->name('logistics.ca.batch.preview');
    Route::post('/logistics/oversea/ca/wlwy/batch/start', [CanadaOutboundBatchController::class, 'start'])
        ->middleware([...$execution, 'throttle:100,1,erp-logistics:ca.batch.start:'])->name('logistics.ca.batch.start');
    Route::get('/logistics/oversea/ca/wlwy/batch/{batchId}/status', [CanadaOutboundBatchController::class, 'status'])
        ->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:ca.batch.status:'])->whereUuid('batchId')->name('logistics.ca.batch.status');
    Route::get('/logistics/oversea/{warehouse}/export', [OverseaWarehouseController::class, 'export'])->middleware('can:logistics.view')->where('warehouse', 'us-ny|us-moreplus|us-3sm|us-sm|us-sj|usa-sj|de-tianyun|ca')->name('logistics.oversea.export');
    Route::post('/logistics/oversea/{warehouse}/tracking-import/preview', [OverseaWarehouseController::class, 'previewTrackingReturn'])->middleware($execution)->where('warehouse', 'us-ny|us-moreplus|us-3sm|us-sm|us-sj|usa-sj|de-tianyun|ca')->name('logistics.oversea.tracking-import.preview');
    Route::post('/logistics/oversea/{warehouse}/tracking-import/apply', [OverseaWarehouseController::class, 'applyTrackingReturn'])->middleware($execution)->where('warehouse', 'us-ny|us-moreplus|us-3sm|us-sm|us-sj|usa-sj|de-tianyun|ca')->name('logistics.oversea.tracking-import.apply');
    Route::patch('/logistics/oversea/orders/{order}/draft', [OverseaWarehouseController::class, 'updateDraft'])->middleware($review)->name('logistics.oversea.draft');
    Route::post('/logistics/oversea/orders/{order}/approve', [OverseaWarehouseController::class, 'approve'])->middleware($review)->name('logistics.oversea.approve');
    Route::post('/logistics/oversea/orders/{order}/reopen-review', [OverseaWarehouseController::class, 'reopenReview'])->middleware($execution)->name('logistics.oversea.reopen-review');
    Route::post('/logistics/oversea/orders/{order}/reject', [OverseaWarehouseController::class, 'reject'])->middleware($review)->name('logistics.oversea.reject');
    Route::get('/logistics/awaiting-tracking', [LogisticsController::class, 'awaitingTracking'])->middleware('can:logistics.view')->name('logistics.awaiting-tracking');
    Route::get('/logistics/in-transit', [LogisticsController::class, 'inTransit'])->middleware('can:logistics.view')->name('logistics.in-transit');
    Route::get('/logistics/exceptions', [LogisticsController::class, 'exceptions'])->middleware('can:logistics.view')->name('logistics.exceptions');
    Route::get('/logistics/review', [LogisticsController::class, 'review'])->middleware('can:logistics.view')->name('logistics.review');
    Route::get('/logistics/completed', [LogisticsController::class, 'completed'])->middleware('can:logistics.view')->name('logistics.completed');
    Route::get('/logistics/cancelled', [LogisticsController::class, 'cancelled'])->middleware('can:logistics.view')->name('logistics.cancelled');
    Route::get('/logistics/rates', [LogisticsRateCenterController::class, 'index'])->middleware('can:logistics.view')->name('logistics.rates');
    Route::get('/logistics/rates/{version}/original', [LogisticsRateCenterController::class, 'download'])->whereNumber('version')->middleware('can:logistics.view')->name('logistics.rates.original');
    Route::post('/logistics/rates/preview', [LogisticsRateCenterController::class, 'preview'])->middleware(['can:logistics.view', 'can:logistics.operate', 'any.permission:logistics.rates.import,system.permissions.manage', 'throttle:100,1,erp-logistics:logistics.rates.preview:'])->name('logistics.rates.preview');
    Route::post('/logistics/rates/draft', [LogisticsRateCenterController::class, 'draft'])->middleware(['can:logistics.view', 'can:logistics.operate', 'any.permission:logistics.rates.import,system.permissions.manage', 'throttle:100,1,erp-logistics:logistics.rates.draft:'])->name('logistics.rates.draft');
    Route::post('/logistics/rates/{version}/approve-germany-domestic', [LogisticsRateCenterController::class, 'approveGermanyDomestic'])->whereNumber('version')->middleware(['can:logistics.view', 'can:logistics.operate', 'can:system.permissions.manage', 'throttle:100,1,erp-logistics:logistics.rates.approve:'])->name('logistics.rates.approve-germany-domestic');
    Route::post('/logistics/rates/quote', [LogisticsRateCenterController::class, 'quote'])->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.rates.quote:'])->name('logistics.rates.quote');
    Route::get('/logistics/carriers', [CarrierController::class, 'index'])->middleware('can:logistics.view')->name('logistics.carriers');
    Route::post('/logistics/carriers', [CarrierController::class, 'store'])->middleware('can:logistics.operate')->name('logistics.carriers.store');
    Route::post('/logistics/carriers/regional-rules', [RegionalRoutingRuleController::class, 'store'])->middleware('can:logistics.operate');
    Route::patch('/logistics/carriers/regional-rules/{regionalRule}', [RegionalRoutingRuleController::class, 'update'])->middleware('can:logistics.operate');
    Route::delete('/logistics/carriers/regional-rules/{regionalRule}', [RegionalRoutingRuleController::class, 'destroy'])->middleware('can:logistics.operate');
    Route::get('/logistics/carriers/country-rules', [CountryCarrierRuleController::class, 'index'])->middleware('can:logistics.view')->name('logistics.carriers.country-rules');
    Route::post('/logistics/carriers/country-rules', [CountryCarrierRuleController::class, 'store'])->middleware('can:logistics.operate');
    Route::patch('/logistics/carriers/country-rules/{rule}', [CountryCarrierRuleController::class, 'update'])->middleware('can:logistics.operate');
    Route::delete('/logistics/carriers/country-rules/{rule}', [CountryCarrierRuleController::class, 'destroy'])->middleware('can:logistics.operate');
    Route::get('/logistics/carriers/{carrier}', [CarrierController::class, 'show'])->middleware('can:logistics.view')->name('logistics.carriers.show');
    Route::patch('/logistics/carriers/{carrier}/customs-rules', [CarrierController::class, 'updateCustomsRules'])->middleware('can:logistics.operate')->name('logistics.carriers.customs-rules');
    Route::patch('/logistics/carriers/{carrier}', [CarrierController::class, 'update'])->middleware('can:logistics.operate')->name('logistics.carriers.update');
    Route::get('/logistics/historical-import', [HistoricalImportController::class, 'index'])->middleware('can:logistics.view')->name('logistics.historical-import');
    Route::get('/logistics/historical-archive', [LegacyShipmentArchiveController::class, 'index'])->name('logistics.legacy-archive');
    Route::post('/logistics/historical-archive/preview', [LegacyShipmentArchiveController::class, 'preview'])->middleware('throttle:10,1')->name('logistics.legacy-archive.preview');
    Route::post('/logistics/historical-archive/{batch}/refresh', [LegacyShipmentArchiveController::class, 'refresh'])->whereNumber('batch')->middleware('throttle:10,1')->name('logistics.legacy-archive.refresh');
    Route::post('/logistics/historical-archive/{batch}/commit', [LegacyShipmentArchiveController::class, 'commit'])->whereNumber('batch')->middleware('throttle:10,1')->name('logistics.legacy-archive.commit');
    Route::post('/logistics/historical-archive/{batch}/rollback', [LegacyShipmentArchiveController::class, 'rollback'])->whereNumber('batch')->middleware('throttle:10,1')->name('logistics.legacy-archive.rollback');
    Route::post('/logistics/historical-import/preview', [HistoricalImportController::class, 'preview'])->middleware('can:logistics.operate')->name('logistics.historical-import.preview');
    Route::post('/logistics/historical-import/{batch}/commit', [HistoricalImportController::class, 'commit'])->middleware('can:logistics.operate')->name('logistics.historical-import.commit');
    Route::post('/logistics/historical-import/{batch}/review-rescue/commit', [HistoricalImportController::class, 'commitReviewRescue'])->middleware('can:logistics.operate')->name('logistics.historical-import.review-rescue.commit');
    Route::post('/logistics/historical-import/{batch}/rescue-attempts/preview', [HistoricalImportController::class, 'previewRescueAttempts'])->middleware('can:logistics.operate')->name('logistics.historical-import.rescue-attempts.preview');
    Route::post('/logistics/historical-import/{batch}/rescue-attempts/{projection}/apply', [HistoricalImportController::class, 'applyRescueAttempts'])->middleware('can:logistics.operate')->whereNumber('projection')->name('logistics.historical-import.rescue-attempts.apply');
    Route::post('/logistics/orders/{order}/draft', [LogisticsController::class, 'saveDraft'])->middleware($execution)->name('logistics.draft');
    Route::post('/logistics/orders/{order}/adopt-recommendation', [LogisticsController::class, 'adoptRecommendation'])->middleware($execution)->name('logistics.adopt-recommendation');
    Route::post('/logistics/wait-stock/batch-allocation/cost-preview', [LogisticsController::class, 'batchAllocationCostPreview'])->middleware([...$allocation, 'throttle:100,1,erp-logistics:logistics.allocation.batch-cost-preview:'])->name('logistics.fulfillment-allocation.batch-cost-preview');
    Route::post('/logistics/wait-stock/batch-allocation', [LogisticsController::class, 'batchAllocate'])
        ->middleware([...$allocation, 'throttle:100,1,erp-logistics:logistics.fulfillment-allocation.batch:'])->name('logistics.fulfillment-allocation.batch');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/freeze', [LogisticsController::class, 'freezeAllocation'])->middleware($allocation)->whereNumber('order')->name('logistics.fulfillment-allocation.freeze');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/recommended', [LogisticsController::class, 'submitRecommendedAllocation'])->middleware($allocation)->name('logistics.fulfillment-allocation.recommended');
    Route::get('/logistics/wait-stock/allocation-products', [LogisticsController::class, 'allocationProducts'])->middleware($allocation)->name('logistics.allocation-products');
    Route::get('/logistics/orders/{order}/fulfillment-allocation/rate-preview', [LogisticsController::class, 'allocationRatePreview'])->middleware(['can:logistics.view', 'throttle:100,1,erp-logistics:logistics.allocation.rate-preview:'])->whereNumber('order')->name('logistics.fulfillment-allocation.rate-preview');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/cost-preview', [LogisticsController::class, 'allocationCostPreview'])->middleware([...$allocation, 'throttle:100,1,erp-logistics:logistics.allocation.cost-preview:'])->whereNumber('order')->name('logistics.fulfillment-allocation.cost-preview');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/preflight', [LogisticsController::class, 'preflightManualAllocation'])->middleware($allocation)->name('logistics.fulfillment-allocation.preflight');
    Route::get('/logistics/orders/{order}/fulfillment-allocation/status', [LogisticsController::class, 'allocationSubmissionStatus'])->middleware($allocation)->name('logistics.fulfillment-allocation.status');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/reset', [LogisticsController::class, 'resetParentAllocation'])->middleware($allocation)->name('logistics.fulfillment-allocation.reset');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/manual', [LogisticsController::class, 'submitManualAllocation'])->middleware($allocation)->name('logistics.fulfillment-allocation.manual');
    Route::post('/logistics/orders/{order}/fulfillment-allocation/quick', [LogisticsController::class, 'submitQuickAllocation'])->middleware($allocation)->name('logistics.fulfillment-allocation.quick');
    Route::post('/logistics/orders/{order}/reallocate-pending-fulfillment', [LogisticsController::class, 'reallocatePendingFulfillment'])->middleware($allocation)->name('logistics.fulfillment.reallocate-pending');
    Route::post('/logistics/orders/{order}/replacement-fulfillments', [LogisticsController::class, 'createReplacementFulfillment'])->middleware($execution)->name('logistics.replacement-fulfillments.store');
    Route::get('/logistics/orders/{order}/payload', [LogisticsController::class, 'payload'])->middleware('can:logistics.view')->name('logistics.payload');
    Route::post('/logistics/orders/{order}/ship', [LogisticsController::class, 'markShipped'])->middleware($execution)->name('logistics.ship');
    Route::post('/logistics/orders/{order}/reopen', [LogisticsController::class, 'reopen'])->middleware($allocation)->name('logistics.reopen');
    Route::post('/logistics/orders/{order}/update-tracking', [LogisticsController::class, 'updateTracking'])->middleware($execution)->name('logistics.update-tracking');
    Route::post('/logistics/orders/{order}/mark-exception', [LogisticsController::class, 'markException'])->middleware($execution)->name('logistics.mark-exception');
    Route::post('/logistics/orders/{order}/manual-takeover', function (Request $request, Order $order, WarehouseExceptionResolution $resolution) {
        $data = $request->validate(['expected_workflow_revision' => ['required', 'integer', 'min:0'],
            'risk_protocol' => ['sometimes', 'boolean'], 'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096']]);

        return response()->json($resolution->takeOver($order, $request->user(), (int) $data['expected_workflow_revision'],
            ($data['risk_protocol'] ?? false) ? ['confirmation' => $data['risk_confirmation'] ?? null] : null));
    })->middleware($execution)->whereNumber('order')->name('logistics.manual-takeover');
    Route::post('/logistics/orders/{order}/transfer-unsubmitted-fulfillment', function (Request $request, Order $order, PendingFulfillmentReallocationService $service) {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', 'min:1'],
            'expected_workflow_revision' => ['required', 'integer', 'min:0'],
            'expected_routing_revision' => ['required', 'integer', 'min:0'],
            'confirmed' => ['required', 'accepted'],
            'note' => ['required', 'string', 'max:1000'],
            'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        if ($order->fulfillment_parent_id === null) {
            $allocation = app(FulfillmentAllocationSubmissionService::class)->transferUnsubmittedRoot(
                $order, (int) $data['warehouse_id'], $request->user(), (int) $data['expected_routing_revision'],
                (int) $data['expected_workflow_revision'], $data['note'], $data['risk_confirmation'] ?? null);
            $pending = $allocation->status === AllocationCostReviewSettings::PENDING;

            return response()->json(['status' => $pending ? 'cost_review_pending' : 'reallocated',
                'order_id' => (int) $order->id, 'warehouse_id' => $order->fresh('shipment')->shipment?->warehouse_id,
                'provider_post' => false, 'message' => $pending ? '已提交费用审核，原仓保留。' : '原订单已改仓，请完成目标仓审核。']);
        }
        $updated = $service->reallocateUnsubmittedChild($order, (int) $data['warehouse_id'], $request->user(),
            (int) $data['expected_routing_revision'], (int) $data['expected_workflow_revision'], $data['note']);
        $pending = $updated->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING;
        $message = $pending ? '改仓方案已提交费用审核，批准前保留原仓。' : '原子单已改仓，请完成目标仓审核。';
        if (! $request->expectsJson()) {
            return back()->with('success', $message);
        }

        return response()->json(['status' => $pending ? 'cost_review_pending' : 'reallocated',
            'order_id' => (int) $updated->id, 'warehouse_id' => $updated->shipment?->warehouse_id,
            'provider_post' => false, 'message' => $message]);
    })->middleware([...$execution, 'throttle:100,1,erp-logistics:logistics.transfer-unsubmitted:'])->whereNumber('order')->name('logistics.transfer-unsubmitted-fulfillment');
    Route::post('/logistics/orders/{order}/transfer-cancelled-moreplus-to-ny', function (Request $request, Order $order, PendingFulfillmentReallocationService $service) {
        $data = $request->validate([
            'expected_workflow_revision' => ['required', 'integer', 'min:0'],
            'expected_routing_revision' => ['required', 'integer', 'min:0'],
            'confirmed' => ['required', 'accepted'],
        ]);
        try {
            $updated = $service->reallocateCancelledMorePlusToNy($order, $request->user(),
                (int) $data['expected_routing_revision'], (int) $data['expected_workflow_revision'],
                '员工确认核实原仓取消并申请原单转美东；保留历史，不触发仓库建单。');
        } catch (RuntimeException $error) {
            if ($error instanceof HttpExceptionInterface) {
                throw $error;
            }
            $code = preg_match('/^[A-Z0-9_]{5,100}$/D', $error->getMessage()) ? $error->getMessage() : 'SHIPOUT_TRANSFER_CHECK_UNAVAILABLE';

            return response()->json(['message' => ShipOutFailureReason::message($code).'（'.$code.'）'], 409);
        }
        $pending = $updated->fulfillmentAllocation?->status === AllocationCostReviewSettings::PENDING;

        return response()->json(['status' => $pending ? 'cost_review_pending' : 'reallocated',
            'order_id' => (int) $updated->id,
            'warehouse_id' => $updated->shipment?->warehouse_id,
            'provider_post' => false,
            'message' => $pending ? '已提交管理员费用审核，原仓保留；批准后才转至美东。' : '原订单已转美东并预留库存，请到美东待审核列表继续。']);
    })->middleware([...$execution, 'throttle:100,1,erp-logistics:logistics.transfer-cancelled-moreplus:'])->whereNumber('order')->name('logistics.transfer-cancelled-moreplus-to-ny');
    Route::post('/logistics/orders/{order}/resolve-workbench-exception', function (Request $request, Order $order, WarehouseExceptionResolution $resolution) {
        $data = $request->validate(['expected_workflow_revision' => ['required', 'integer', 'min:0'],
            'risk_protocol' => ['sometimes', 'boolean'], 'risk_confirmation' => ['sometimes', 'nullable', 'string', 'max:4096']]);

        return response()->json($resolution->resolve($order, $request->user(), (int) $data['expected_workflow_revision'],
            ($data['risk_protocol'] ?? false) ? ['confirmation' => $data['risk_confirmation'] ?? null] : null));
    })->middleware($execution)->whereNumber('order')->name('logistics.resolve-workbench-exception');
    Route::post('/logistics/orders/{order}/resolve-exception', [LogisticsController::class, 'resolveException'])->middleware($execution)->name('logistics.resolve-exception');
    Route::post('/logistics/orders/{order}/review', [LogisticsController::class, 'decideReview'])->middleware($execution)->name('logistics.review.decide');
    Route::post('/logistics/orders/{order}/pause', [LogisticsController::class, 'pause'])->middleware($execution)->name('logistics.pause');
    Route::post('/logistics/orders/{order}/redispatch', [LogisticsController::class, 'redispatch'])->middleware($execution)->name('logistics.redispatch');
    Route::post('/logistics/orders/{order}/reship', [LogisticsController::class, 'reship'])->middleware($execution)->name('logistics.reship');
    Route::post('/logistics/orders/{order}/contact-user', [LogisticsController::class, 'contactUser'])->middleware($execution)->name('logistics.contact-user');
    Route::post('/logistics/orders/{order}/cancel-exception', [LogisticsController::class, 'cancelException'])->middleware($execution)->name('logistics.cancel-exception');
    Route::post('/logistics/orders/{order}/mark-completed', [LogisticsController::class, 'markCompleted'])->middleware($execution)->name('logistics.mark-completed');
});
